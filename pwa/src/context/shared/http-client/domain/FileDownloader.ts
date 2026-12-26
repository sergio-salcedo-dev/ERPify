import type { RequestOptions } from "./HttpClient";

/** The bytes of a 2xx answer, and the `Content-Disposition` they came with, unparsed. */
export interface DownloadedFile {
  readonly content: Blob;
  readonly contentDisposition: string | null;
}

/**
 * Reads a file the API answers with. A port of its own beside `HttpClient`, whose every verb speaks JSON, over the
 * same transport: the timeout, the expiry bounce and the Problem Details parsing are the ones every request has.
 *
 * A server that fails after it has begun to send cannot change its status any more, so a file is accepted only when
 * it is exactly as long as the server said it would be.
 */
export interface FileDownloader {
  download(url: string, options?: RequestOptions): Promise<DownloadedFile>;
}
