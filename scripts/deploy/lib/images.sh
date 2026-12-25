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

# The read-back hands every member to a command (`--to-command`), which only GNU tar does.
images_require_tar() {
  [[ "$(tar --version 2>/dev/null)" == *'GNU tar'* ]] || { log_error "GNU tar not found."; exit 1; }
}

# Runs a script in a one-off container of the php image, which mounts the image
# volume where the application does and writes as the user that serves it. The
# entrypoint is replaced: it would boot the kernel and wait for the database.
# $1 = sh script; stdin and stdout are the caller's.
images_sh() {
  compose run --rm --no-deps -T --entrypoint sh php -euc "$1"
}

# The images a dump expects: one list line per row without an origin.
# Fails when the dump holds no `image` table of the known shape, because an empty
# answer would read as "there is nothing to back up".
# $1 = db-<stamp>.dump
images_of_dump() {
  compose exec -T database pg_restore -f - --data-only --schema=public --table=image < "$1" \
    | awk -F '\t' '
        /^COPY public\.image \(/ && !copying {
          columns = $0
          sub(/^[^(]*\(/, "", columns); sub(/\).*$/, "", columns)
          count = split(columns, names, /, */)
          for (i = 1; i <= count; i++) at[names[i]] = i
          copying = 1
          known = (at["id"] && at["digest"] && at["origin_id"])
          next
        }
        copying && $0 == "\\." { copying = 0; next }
        copying && known && $(at["origin_id"]) == "\\N" {
          id = $(at["id"]); digest = $(at["digest"])
          if (id !~ /^[0-9a-f-]+$/ || length(id) != 36 || digest !~ /^[0-9a-f]+$/ || length(digest) != 64) bad = 1
          print digest "  " substr(id, 33, 2) "/" substr(id, 35, 2) "/" id
        }
        END { exit (known && !bad) ? 0 : 1 }' \
    | LC_ALL=C sort
}

# What an archive really holds: every member is read back and hashed. Non-zero
# when tar could not read the archive to its end; the members read so far are
# still listed.
# $1 = images-<stamp>.tar
images_of_archive() {
  tar -xf "$1" --to-command='sum=$(sha256sum) && printf "%s  %s\n" "${sum%% *}" "$TAR_FILENAME"' 2>/dev/null \
    | LC_ALL=C sort
}

# The keys of the images the live database holds without an origin.
images_live_keys() {
  compose exec -T database sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -v ON_ERROR_STOP=1 -At -c "
    SELECT substr(id::text, 33, 2) || chr(47) || right(id::text, 2) || chr(47) || id::text
    FROM image WHERE origin_id IS NULL"' < /dev/null \
    | LC_ALL=C sort
}

# Streams the bytes of a list out of the volume as a tar. An object that is absent
# or unreadable is skipped here and found by the caller's read-back, so tar's
# "some files changed" (1) is not a failure while a missing root (2) is.
# $1 = list
images_archive() {
  images_sh '
    cut -c67- > /tmp/keys
    tar -C "$STORAGE_LOCAL_PATH/images" -cf - --ignore-failed-read --warning=no-failed-read \
      --verbatim-files-from -T /tmp/keys || [ $? -eq 1 ]' < "$1"
}

# Unpacks the listed members beside the live store, on the same volume, and proves
# each one against its digest where it now lies. The live store is not touched.
# $1 = list, $2 = images-<stamp>.tar
images_stage() {
  { cat "$1"; echo; cat "$2"; } | images_sh '
    staged="$STORAGE_LOCAL_PATH/.images-restoring"
    rm -rf "$staged"; mkdir "$staged"
    while IFS= read -r line && [ -n "$line" ]; do printf "%s\n" "$line"; done > /tmp/list
    [ -s /tmp/list ] || { cat > /dev/null; exit 0; }
    cut -c67- /tmp/list > /tmp/keys
    # An archive cut short makes tar fail after it unpacked what is there: the digests decide.
    tar -C "$staged" -xf - --no-same-owner --verbatim-files-from -T /tmp/keys 2> /dev/null || true
    cat > /dev/null
    cd "$staged"
    sha256sum --check --strict --status /tmp/list'
}

images_discard_staged() {
  images_sh 'rm -rf "$STORAGE_LOCAL_PATH/.images-restoring"' < /dev/null
}

# Puts the staged store in the place of the live one. The whole store is replaced,
# so an image stored after the dump does not stay behind with no row to find it by.
# Two renames on one volume; a run cut between them leaves no store, which the
# application reports loudly and the next restore repairs.
images_install_staged() {
  images_sh '
    cd "$STORAGE_LOCAL_PATH"
    [ -d .images-restoring ]
    rm -rf .images-replaced
    [ ! -d images ] || mv images .images-replaced
    mv .images-restoring images
    rm -rf .images-replaced' < /dev/null
}

# Without an archive the live store is all there is: keep the objects the dump has
# a row for and delete the rest, which no row and so no erasure could ever reach.
# Prints the lines of the listed images that have no intact bytes left.
# $1 = list
images_keep_only() {
  images_sh '
    mkdir -p "$STORAGE_LOCAL_PATH/images"; cd "$STORAGE_LOCAL_PATH/images"
    cat > /tmp/list
    cut -c67- /tmp/list | LC_ALL=C sort > /tmp/keys
    find . -type f -printf "%P\n" | LC_ALL=C sort | LC_ALL=C comm -23 - /tmp/keys > /tmp/extra
    while IFS= read -r key; do rm -f -- "$key"; done < /tmp/extra
    while IFS= read -r line; do
      printf "%s\n" "$line" | sha256sum --check --strict --status 2> /dev/null || printf "%s\n" "$line"
    done < /tmp/list' < "$1"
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
