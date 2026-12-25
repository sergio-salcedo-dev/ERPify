# =============================================================================
# lib/images.sh — the stored images' half of a backup and of a restore
# =============================================================================
# Sourced by backup-prod.sh and restore-prod.sh after lib/common.sh.
#
# WHICH IMAGES. The rows of the DUMP decide, never the content of the volume: an
# archive holds the bytes of every `image` row of its dump that has no origin
# (bank logos, user avatars), and nothing else. A row WITH an origin is a page
# preview of a document, kept in plaintext outside that document's encryption, so
# archiving it would keep a legible page that destroying the document's key does
# not reach. Its bytes are left out here and its row is dropped by the restore:
# the preview route renders the page again on its next view.
#
# A list is `sha256sum` format, `<digest>  <key>`, sorted in the C locale so that
# `comm` can compare two of them. The key repeats the layout of
# FlysystemImageStorage::keyFor(); BackupProdImagesGateTest plants its fixture
# through that adapter, so the two cannot drift apart unnoticed.
#
# Every list names images of natural persons: they live in a private work
# directory the callers delete, and no identifier is ever printed.
#
# The single quotes around every script below are load-bearing: a container's shell
# (or tar, for TAR_FILENAME) expands the variables inside, not this one.
#
# shellcheck shell=bash
# shellcheck disable=SC2016

# Room left over whatever the images take, on this host and on the volume.
export IMAGES_MARGIN_KIB=65536

# The read-back hands every member to a command (`--to-command`), which only GNU tar does.
images_require_tar() {
  [[ "$(tar --version 2>/dev/null)" == *'GNU tar'* ]] || { log_error "GNU tar not found."; exit 1; }
}

# Runs a script in a one-off container of the php image, which mounts the image
# volume where the application does and writes as the user that serves it. The
# entrypoint is replaced: it would boot the kernel and wait for the database.
# $1 = sh script, then its arguments; stdin and stdout are the caller's. What a tool
# says on stderr is dropped inside each script, because it names the key it failed on.
images_sh() {
  local script="$1"
  shift
  compose run --rm --no-deps -T --entrypoint sh php -euc "$script" sh "$@"
}

# The images a dump expects: one list line per row without an origin.
# Fails when the dump holds no `image` table of the known shape, because an empty
# answer would read as "there is nothing to back up". Returns 2 when it is the
# list that could not be written, which says nothing about the dump.
# $1 = db-<stamp>.dump, $2 = file that receives the space the images take, in KiB
images_of_dump() {
  local codes
  compose exec -T database pg_restore -f - --data-only --schema=public --table=image < "$1" \
    | awk -F '\t' -v space="$2" '
        /^COPY public\.image \(/ && !copying {
          columns = $0
          sub(/^[^(]*\(/, "", columns); sub(/\).*$/, "", columns)
          count = split(columns, names, /, */)
          for (i = 1; i <= count; i++) at[names[i]] = i
          copying = 1
          known = (at["id"] && at["digest"] && at["byte_size"] && at["origin_id"])
          next
        }
        copying && $0 == "\\." { copying = 0; next }
        copying && known && $(at["origin_id"]) == "\\N" {
          id = $(at["id"]); digest = $(at["digest"])
          if (id !~ /^[0-9a-f-]+$/ || length(id) != 36 || digest !~ /^[0-9a-f]+$/ || length(digest) != 64) bad = 1
          # Whole blocks: a store of small pictures takes more room than their bytes add up to.
          kib += 4 * int($(at["byte_size"]) / 4096 + 1)
          print digest "  " substr(id, 33, 2) "/" substr(id, 35, 2) "/" id
        }
        END { print kib + 0 > space; exit (known && !bad) ? 0 : 1 }' \
    | LC_ALL=C sort
  codes=("${PIPESTATUS[@]}")
  (( codes[2] == 0 )) || return 2
  (( codes[0] == 0 && codes[1] == 0 ))
}

# What an archive really holds: every member is read back and hashed. Returns 1
# when tar could not read the archive to its end, with the members read so far
# still listed, and 2 when it is the list that could not be written.
# $1 = images-<stamp>.tar
images_of_archive() {
  local codes
  tar -xf "$1" --to-command='sum=$(sha256sum) && printf "%s  %s\n" "${sum%% *}" "$TAR_FILENAME"' 2>/dev/null \
    | LC_ALL=C sort
  codes=("${PIPESTATUS[@]}")
  (( codes[1] == 0 )) || return 2
  (( codes[0] == 0 ))
}

# The images a backup found deleted since its dump, as the archive records them: a
# list of its own in a member no key can be spelled like. It lets a restore tell a
# row that was already going away from a picture that is missing. Empty when the
# archive carries none.
# $1 = images-<stamp>.tar
images_deleted_since_dump() { tar -xOf "$1" .deleted 2> /dev/null || true; }

# $1 = image archive, $2 = directory holding the `.deleted` list
images_record_deleted() {
  tar -C "$2" -rf "$1" .deleted && images_deleted_since_dump "$1" | cmp -s - "$2/.deleted"
}

# Free space of a directory on this host, in KiB.
images_free_kib() { df -Pk "$1" | awk 'NR==2 {print $4}'; }

# The keys of the images the live database holds without an origin.
images_live_keys() {
  compose exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -At -c "
    SELECT substr(id::text, 33, 2) || chr(47) || right(id::text, 2) || chr(47) || id::text
    FROM image WHERE origin_id IS NULL"' < /dev/null \
    | LC_ALL=C sort
}

# Puts the volume back in one piece after a run that was killed: it may have left a
# store unpacked and never installed, and one set aside. The store set aside is the
# live one when the run died between the two renames of images_install_staged, which
# is recognised by the live store being absent, or empty (any start of the
# application creates the directory), or by the unpacked store still being there.
# Pictures uploaded in the meantime stay: keys are unique, so the two only add up.
IMAGES_RECOVER='
    cd "$STORAGE_LOCAL_PATH"
    if [ -d .images-replaced ]; then
      if [ ! -d images ]; then
        mv .images-replaced images
      elif [ -d .images-restoring ] || [ -z "$(find images -type f -print -quit)" ]; then
        find .images-replaced -type f -printf "%P\n" | while IFS= read -r key; do
          [ -e "images/$key" ] || { mkdir -p "images/${key%/*}"; ln ".images-replaced/$key" "images/$key" 2> /dev/null; }
        done
      fi
      rm -rf .images-replaced 2> /dev/null
    fi
    rm -rf .images-restoring 2> /dev/null
'

images_recover() { images_sh "$IMAGES_RECOVER" < /dev/null; }

# Streams the bytes of a list out of the volume as a tar. An object that is absent
# or unreadable is skipped here and found by the caller's read-back, so tar's
# "some files changed" (1) is not a failure while a missing root (2) is.
# $1 = list
images_archive() {
  images_sh '
    cut -c67- > /tmp/keys
    tar -C "$STORAGE_LOCAL_PATH/images" -cf - --ignore-failed-read --warning=no-failed-read \
      --verbatim-files-from -T /tmp/keys 2> /dev/null || [ $? -eq 1 ]' < "$1"
}

# Unpacks the listed members beside the live store, on the same volume, and proves
# each one against its digest where it now lies. The live store is not touched.
# The number of lines is passed apart from them: a list that did not arrive whole
# must not read as a store with fewer pictures. Returns 28 when the volume is short
# of room.
# $1 = list, $2 = images-<stamp>.tar (read only when the list names something), $3 = KiB needed
images_stage() {
  { cat "$1"; echo; [[ ! -s "$1" ]] || cat "$2"; } | images_sh "$IMAGES_RECOVER"'
    [ "$(df -Pk . | tail -n 1 | tr -s " " | cut -d " " -f 4)" -ge "$2" ] || { cat > /dev/null; exit 28; }
    mkdir .images-restoring
    while IFS= read -r line && [ -n "$line" ]; do printf "%s\n" "$line"; done > /tmp/list
    [ "$(wc -l < /tmp/list)" -eq "$1" ]
    [ "$1" -gt 0 ] || { cat > /dev/null; exit 0; }
    cut -c67- /tmp/list > /tmp/keys
    # An archive cut short makes tar fail after it unpacked what is there: the digests decide.
    tar -C .images-restoring -xf - --no-same-owner --verbatim-files-from -T /tmp/keys 2> /dev/null || true
    cat > /dev/null
    cd .images-restoring
    sha256sum --check --strict --status /tmp/list 2> /dev/null' "$(images_count "$1")" "$3"
}

# Adds to the staged store the listed images whose intact bytes the live store still
# holds, and prints the lines of those nobody has any more.
# $1 = list
images_salvage() {
  local listed
  listed="$(images_count "$1")"
  images_sh '
    cd "$STORAGE_LOCAL_PATH"
    staged="$PWD/.images-restoring"
    [ -d "$staged" ]
    cat > /tmp/list
    [ "$(wc -l < /tmp/list)" -eq "$1" ]
    mkdir -p images; cd images
    while IFS= read -r line; do
      key="${line#*  }"
      if printf "%s\n" "$line" | sha256sum --check --strict --status 2> /dev/null; then
        mkdir -p "$staged/${key%/*}"
        ln "$key" "$staged/$key" 2> /dev/null
      else
        printf "%s\n" "$line"
      fi
    done < /tmp/list' "$listed" < "$1"
}

# Puts the staged store in the place of the live one. The whole store is replaced,
# so an image stored after the dump does not stay behind with no row to find it by.
# Two renames on one volume; IMAGES_RECOVER repairs a run cut between them.
images_install_staged() {
  images_sh '
    cd "$STORAGE_LOCAL_PATH"
    [ -d .images-restoring ]
    [ ! -e .images-replaced ]
    [ ! -d images ] || mv images .images-replaced
    mv .images-restoring images
    rm -rf .images-replaced 2> /dev/null' < /dev/null
}

# Deletes the rows of images whose bytes are gone for good, so that no row promises
# a picture nobody has: the logo or the avatar then reads as absent, exactly as it
# does over missing bytes, and the next backup is not red over a loss already accepted.
# $1 = list
images_forget_rows() {
  { echo 'CREATE TEMP TABLE lost_image (id uuid);'; echo 'COPY lost_image FROM stdin;'
    sed 's|.*/||' "$1"; echo '\.'
    echo 'DELETE FROM image USING lost_image WHERE image.id = lost_image.id;'; } \
    | compose exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -q -1 -f -'
}

# Work directories of runs killed before they could clean up: they hold lists of
# people's pictures, and an archive under way. The caller holds the lock both scripts take.
# $1 = BACKUP_DIR
images_sweep_work() {
  find "$1" -maxdepth 1 -type d \( -name '.backup-work.*' -o -name '.restore-work.*' \) -exec rm -rf {} +
}

# Number of lines of a list.
images_count() { wc -l < "$1" | tr -d ' '; }
