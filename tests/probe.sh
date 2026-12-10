#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C
base=$(cd "$(dirname "$0")/.." && pwd)
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/tree"/{small,big,remote,same} "$tmp/cache" "$tmp/logs"/mysql
dd if=/dev/zero of="$tmp/tree/small/seed" bs=4096 count=1 status=none
dd if=/dev/zero of="$tmp/tree/big/seed" bs=4096 count=8 status=none
dd if=/dev/zero of="$tmp/tree/remote/seed" bs=4096 count=16 status=none
dd if=/dev/zero of="$tmp/tree/same/seed" bs=4096 count=16 status=none
printf 'old' > "$tmp/cache/pkg.deb"
printf 'old' > "$tmp/cache/new.deb"
touch -d '12 days ago' "$tmp/cache/pkg.deb"
printf 'log' > "$tmp/logs/app.log.1.gz"
printf 'active' > "$tmp/logs/app.log"
printf 'binlog' > "$tmp/logs/mysql/binlog.123"
touch -d '45 days ago' "$tmp/logs/app.log.1.gz" "$tmp/logs/app.log" "$tmp/logs/mysql/binlog.123"
ln -s "$tmp/logs/app.log.1.gz" "$tmp/logs/link.log.1.gz"
cat > "$tmp/mountinfo" <<MOUNTS
1 0 8:0 / / rw - ext4 /dev/root rw
2 1 8:1 / $tmp/tree rw - ext4 /dev/data rw
3 2 0:51 / $tmp/tree/remote rw - nfs4 backup:/srv/data rw
4 2 8:1 /source $tmp/tree/same rw - ext4 /dev/data rw
5 1 0:52 / /mnt/idle rw - autofs systemd rw
6 1 0:53 / /mnt/ready rw - autofs systemd rw
7 6 0:54 / /mnt/ready rw - nfs4 backup:/srv/data rw
8 1 0:55 / /mnt/ambiguous rw - nfs4 old:/srv/data rw
9 8 0:56 / /mnt/ambiguous rw - nfs4 new:/srv/data rw
MOUNTS
sed -e "s|/proc/self/mountinfo|$tmp/mountinfo|g" \
    -e "s|/var/cache/apt/archives|$tmp/cache|g" \
    -e "s|/var/log|$tmp/logs|g" \
    -e "s|/srv)|$tmp/tree)|g" "$base/scripts/probe.sh" > "$tmp/probe.sh"
b64() { printf %s "$1" | base64 -w0; }
probe() { bash "$tmp/probe.sh" "$@"; }
mounts=$(probe mounts /mnt/idle /mnt/ready /mnt/missing /mnt/ambiguous)
for pair in idle:autofs ready:nfs4 missing:missing ambiguous:ambiguous; do
    grep -Fq $'EXPECT\t'"$(b64 "/mnt/${pair%:*}")"$'\t'"$(b64 "${pair#*:}")" <<< "$mounts"
done
probe guard /mnt/ready nfs4 backup:/srv/data
for pair in missing:backup ready:wrong idle:backup ambiguous:new; do
    if probe guard "/mnt/${pair%:*}" nfs4 "${pair#*:}:/srv/data" >/dev/null 2>&1; then echo 'Unsafe guard accepted'; exit 1; fi
done
usage=$(probe usage "$tmp/tree")
grep -q '^CAP' <<< "$usage"
mapfile -t dirs < <(grep '^DIR' <<< "$usage")
[[ ${#dirs[@]} == 2 && ${dirs[0]} == *"$(b64 "$tmp/tree/big")" && ${dirs[1]} == *"$(b64 "$tmp/tree/small")" ]]
cleanup=$(probe cleanup)
grep -Eq $'^CLEAN\tapt\t1\t[0-9]+\tcomplete$' <<< "$cleanup"
grep -Eq $'^CLEAN\tlogs\t1\t[0-9]+\tcomplete$' <<< "$cleanup"
[[ -f $tmp/cache/pkg.deb && -f $tmp/logs/app.log.1.gz && -f $tmp/logs/mysql/binlog.123 ]]
echo 'Linux probe tests passed'
