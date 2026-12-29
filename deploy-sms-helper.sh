#!/bin/sh
set -eu
root=${1:?Missing document root}

# Replace each file atomically so concurrent SMS requests never read a partial file.
publish() {
    tmp=$(mktemp "$2.XXXXXX.php")
    /bin/cp "$1" "$tmp"
    chmod 0644 "$tmp"
    /bin/mv -f "$tmp" "$2"
}

for dir in "$root" "$root/crm"; do
    [ -f "$dir/SMS.php" ] || continue
    # SMS.php finds serial-utils and lottery-sync independently. The lottery
    # module requires its sibling, so both paths must resolve to one file.
    lib="$dir"
    for candidate in "$dir/sms_lib" "$dir/crm-php/crm"; do
        [ -f "$candidate/serial-utils.php" ] || continue
        lib="$candidate"
        break
    done
    publish sms_lib/serial-utils.php "$lib/serial-utils.php"
    if [ "$lib" != "$dir" ]; then
        if [ -f "$dir/serial-utils.php" ]; then
            publish serial-utils.php "$dir/serial-utils.php"
        fi
    fi
    echo "Updated SMS seller helper for $dir/SMS.php"
    exit 0
done
echo "SMS.php missing under $root or $root/crm. SMS helper was not deployed." >&2
exit 1
