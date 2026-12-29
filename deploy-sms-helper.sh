#!/bin/sh
set -eu
root=${1:?Missing document root}

# Match SMS.php's lookup order. Keep the server-owned webhook and credentials intact.
for dir in "$root" "$root/crm"; do
    [ -f "$dir/SMS.php" ] || continue
    for lib in "$dir" "$dir/sms_lib" "$dir/crm-php/crm"; do
        target="$lib/serial-utils.php"
        [ -f "$target" ] || continue
        /bin/cp serial-utils.php "$target"
        echo "Updated $target"
        exit 0
    done
    /bin/cp serial-utils.php "$dir/serial-utils.php"
    echo "Installed $dir/serial-utils.php"
    exit 0
done
echo "SMS.php missing under $root or $root/crm. SMS helper was not deployed." >&2
exit 1
