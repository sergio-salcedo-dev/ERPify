#!/usr/bin/python3 -I
"""The page renderer of the Documents preview (compose service `renderer`).

It receives one PDF over TCP, renders one page with poppler's `pdftoppm` and answers the PNG. It holds no secret, reads
no environment, knows no document id and logs nothing a PDF said: the only lines it writes are its own start, and one
per failed render carrying a status name and a duration.

Wire protocol, all integers big-endian:

    request   magic "ERPR" | version (1) | command (1) | page (2) | length (8)
              RENDER: `length` bytes of PDF, then one commit byte 0x01
              PING:   nothing more (page and length are zero)
    response  magic "ERPA" | status (1) | length (4) | body

A connection holds a body slot from its header to its end, and a render slot only once the whole original and the
commit byte have arrived, so a peer that sends slowly holds no renderer and is dropped at a fixed receive time. A
connection that has sent no header is dropped after a few seconds, which keeps the probe answerable.

The commit byte is the caller's statement that the bytes it sent are the ones it meant to send: the API checks the
digest and the size of what it unsealed while it streams, and a connection that ends without the commit is discarded
unrendered. The limits below are mirrored by `PreviewPolicy` in the API and held equal by `DocumentRendererGateTest`.
"""

import ctypes
import os
import re
import resource
import shutil
import signal
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time

LISTEN_PORT = 3320
WORK_DIR = "/work"

MAX_INPUT_BYTES = 104857600
MAX_OUTPUT_BYTES = 16777216
MAX_PAGE = 10
SCALE_TO_PIXELS = 1600
MAX_CONCURRENT_RENDERS = 2
MAX_BODIES = 3
MAX_CONNECTIONS = 32
HEADER_TIMEOUT_SECONDS = 5
RECEIVE_IDLE_SECONDS = 10
RECEIVE_TOTAL_SECONDS = 60
DESCRIPTION_TAIL_BYTES = 4096
INSPECT_TIMEOUT_SECONDS = 10
RENDER_TIMEOUT_SECONDS = 20
TOOL_ADDRESS_SPACE_BYTES = 1073741824
TOOL_CPU_SECONDS = 20

REQUEST_MAGIC = b"ERPR"
RESPONSE_MAGIC = b"ERPA"
PROTOCOL_VERSION = 1
COMMAND_RENDER = 1
COMMAND_PING = 2
COMMIT = b"\x01"

STATUS_OK = 0
STATUS_PONG = 1
STATUS_PAGE_OUT_OF_RANGE = 2
STATUS_NOT_RENDERABLE = 3
STATUS_LIMIT_EXCEEDED = 4
STATUS_BUSY = 5
STATUS_BAD_REQUEST = 6
STATUS_FAILED = 7

STATUS_NAMES = {
    STATUS_PAGE_OUT_OF_RANGE: "page-out-of-range",
    STATUS_NOT_RENDERABLE: "not-renderable",
    STATUS_LIMIT_EXCEEDED: "limit-exceeded",
    STATUS_BUSY: "busy",
    STATUS_BAD_REQUEST: "bad-request",
    STATUS_FAILED: "failed",
}

HEADER = struct.Struct(">4sBBHQ")
PAGES_LINE = re.compile(rb"^Pages:[ \t]+(\d{1,9})[ \t]*$", re.MULTILINE)

PR_SET_DUMPABLE = 4

render_slots = threading.BoundedSemaphore(MAX_CONCURRENT_RENDERS)
body_slots = threading.BoundedSemaphore(MAX_BODIES)
connection_slots = threading.BoundedSemaphore(MAX_CONNECTIONS)


class Refusal(Exception):
    def __init__(self, status):
        super().__init__(STATUS_NAMES[status])
        self.status = status


class Abandoned(Exception):
    """The caller went away, or never committed: nothing is rendered and nothing is answered."""


def receive_exactly(connection, count, deadline):
    chunks = []
    remaining = count
    while remaining > 0:
        if time.monotonic() > deadline:
            raise Abandoned()
        chunk = connection.recv(min(remaining, 65536))
        if not chunk:
            raise Abandoned()
        chunks.append(chunk)
        remaining -= len(chunk)
    return b"".join(chunks)


def receive_into_file(connection, path, length, deadline):
    descriptor = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(descriptor, "wb") as target:
        remaining = length
        while remaining > 0:
            if time.monotonic() > deadline:
                raise Abandoned()
            chunk = connection.recv(min(remaining, 65536))
            if not chunk:
                raise Abandoned()
            target.write(chunk)
            remaining -= len(chunk)


def limit_tool():
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    resource.setrlimit(resource.RLIMIT_AS, (TOOL_ADDRESS_SPACE_BYTES, TOOL_ADDRESS_SPACE_BYTES))
    resource.setrlimit(resource.RLIMIT_CPU, (TOOL_CPU_SECONDS, TOOL_CPU_SECONDS))
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_OUTPUT_BYTES, MAX_OUTPUT_BYTES))
    resource.setrlimit(resource.RLIMIT_NOFILE, (64, 64))
    # Last: the tool is exec'd into this process, and from here it can start no other.
    resource.setrlimit(resource.RLIMIT_NPROC, (0, 0))


def kill_group(process):
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except OSError:
        pass


def run_tool(arguments, work_dir, timeout, capture):
    """Runs one poppler tool with no environment, no stdin and no shell, and answers the END of what it printed
    (nothing unless `capture`). A tool that had to be killed, or that a resource limit ended, is a limit answer; any
    other failure means the PDF cannot be rendered. Whatever happens, its process group is killed before this
    returns."""
    process = subprocess.Popen(
        arguments,
        cwd=work_dir,
        env={},
        stdin=subprocess.DEVNULL,
        stdout=subprocess.PIPE if capture else subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
        preexec_fn=limit_tool,
        start_new_session=True,
        close_fds=True,
    )
    timed_out = threading.Event()

    def expire():
        timed_out.set()
        kill_group(process)

    timer = threading.Timer(timeout, expire)
    timer.start()
    tail = b""
    try:
        if capture:
            # A document decides how much the tool prints; only the end is kept, however long it is.
            while True:
                chunk = process.stdout.read(65536)
                if not chunk:
                    break
                tail = (tail + chunk)[-DESCRIPTION_TAIL_BYTES:]
        process.wait()
    finally:
        timer.cancel()
        kill_group(process)
        process.wait()
        if process.stdout is not None:
            process.stdout.close()
    if timed_out.is_set() or process.returncode < 0:
        raise Refusal(STATUS_LIMIT_EXCEEDED)
    if process.returncode != 0:
        raise Refusal(STATUS_NOT_RENDERABLE)
    return tail


def page_count(work_dir):
    """How many pages poppler says the file has. `pdfinfo` prints the document's own metadata first — strings of any
    length, with any line in them — and then its own fields, of which the count is one and after which nothing is the
    document's text. So only the end of the output is read, and in it the LAST line shaped like the count is
    poppler's: a title can neither push the real line out of reach nor put a forged one after it."""
    described = run_tool(["/usr/bin/pdfinfo", "in.pdf"], work_dir, INSPECT_TIMEOUT_SECONDS, True)
    counts = PAGES_LINE.findall(described)
    if not counts:
        raise Refusal(STATUS_NOT_RENDERABLE)
    return int(counts[-1])


def render(work_dir, page):
    if page > page_count(work_dir):
        raise Refusal(STATUS_PAGE_OUT_OF_RANGE)

    run_tool(
        [
            "/usr/bin/pdftoppm",
            "-f", str(page),
            "-l", str(page),
            "-singlefile",
            "-png",
            "-scale-to", str(SCALE_TO_PIXELS),
            "in.pdf",
            "out",
        ],
        work_dir,
        RENDER_TIMEOUT_SECONDS,
        False,
    )

    rendered = os.path.join(work_dir, "out.png")
    if not os.path.isfile(rendered) or os.path.islink(rendered):
        raise Refusal(STATUS_NOT_RENDERABLE)
    size = os.path.getsize(rendered)
    if size == 0:
        raise Refusal(STATUS_NOT_RENDERABLE)
    if size > MAX_OUTPUT_BYTES:
        raise Refusal(STATUS_LIMIT_EXCEEDED)
    with open(rendered, "rb") as source:
        return source.read()


def answer(connection, status, body=b""):
    connection.sendall(RESPONSE_MAGIC + struct.pack(">BI", status, len(body)) + body)


def serve_render(connection, page, length, deadline):
    if page < 1 or page > MAX_PAGE or length < 1 or length > MAX_INPUT_BYTES:
        raise Refusal(STATUS_BAD_REQUEST)
    if not body_slots.acquire(blocking=False):
        raise Refusal(STATUS_BUSY)
    work_dir = None
    try:
        try:
            work_dir = tempfile.mkdtemp(dir=WORK_DIR)
            receive_into_file(connection, os.path.join(work_dir, "in.pdf"), length, deadline)
            if receive_exactly(connection, 1, deadline) != COMMIT:
                raise Abandoned()
        except (TimeoutError, ConnectionError):
            raise Abandoned()
        # Only a whole, committed original takes a renderer: a peer still sending holds none.
        if not render_slots.acquire(blocking=False):
            raise Refusal(STATUS_BUSY)
        try:
            return render(work_dir, page)
        finally:
            render_slots.release()
    except OSError:
        # The work directory is full, or a process could not be started: a state of this container, not of the
        # document, so the caller is told to come back rather than that the document has no preview.
        raise Refusal(STATUS_BUSY)
    finally:
        if work_dir is not None:
            shutil.rmtree(work_dir, ignore_errors=True)
        body_slots.release()


def serve(connection):
    started = time.monotonic()
    deadline = started + RECEIVE_TOTAL_SECONDS
    try:
        connection.settimeout(HEADER_TIMEOUT_SECONDS)
        header = receive_exactly(connection, HEADER.size, started + HEADER_TIMEOUT_SECONDS)
        connection.settimeout(RECEIVE_IDLE_SECONDS)
        magic, version, command, page, length = HEADER.unpack(header)
        if magic != REQUEST_MAGIC or version != PROTOCOL_VERSION:
            raise Refusal(STATUS_BAD_REQUEST)
        if command == COMMAND_PING:
            answer(connection, STATUS_PONG)
        elif command == COMMAND_RENDER:
            answer(connection, STATUS_OK, serve_render(connection, page, length, deadline))
        else:
            raise Refusal(STATUS_BAD_REQUEST)
    except Refusal as refusal:
        refuse(connection, refusal.status, started)
    except (Abandoned, OSError, struct.error):
        pass
    except Exception:  # noqa: BLE001 - a defect here must cost one answer, never the thread or the slot accounting
        refuse(connection, STATUS_FAILED, started)
    finally:
        try:
            connection.close()
        finally:
            connection_slots.release()


def refuse(connection, status, started):
    print("render refused: %s after %.1fs" % (STATUS_NAMES[status], time.monotonic() - started), flush=True)
    try:
        answer(connection, status)
    except OSError:
        pass


def probe():
    with socket.create_connection(("127.0.0.1", LISTEN_PORT), timeout=3) as connection:
        connection.sendall(HEADER.pack(REQUEST_MAGIC, PROTOCOL_VERSION, COMMAND_PING, 0, 0))
        reply = connection.recv(9)
    return 0 if reply == RESPONSE_MAGIC + struct.pack(">BI", STATUS_PONG, 0) else 1


def main():
    signal.signal(signal.SIGTERM, lambda *_: os._exit(0))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    # The tools run as this process's own user. Undumpable, it cannot be traced by them and its /proc entries are
    # root's, so a tool that is taken over cannot become the server.
    if ctypes.CDLL(None, use_errno=True).prctl(PR_SET_DUMPABLE, 0, 0, 0, 0) != 0:
        raise SystemExit("the server could not make itself undumpable")
    listener = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    listener.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    listener.bind(("0.0.0.0", LISTEN_PORT))
    listener.listen(MAX_CONNECTIONS)
    print("renderer listening on %d" % LISTEN_PORT, flush=True)
    while True:
        connection, _ = listener.accept()
        if not connection_slots.acquire(blocking=False):
            connection.close()
            continue
        threading.Thread(target=serve, args=(connection,), daemon=True).start()


if __name__ == "__main__":
    sys.exit(probe() if sys.argv[1:] == ["--probe"] else main())
