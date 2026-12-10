#!/usr/bin/env bash
# Runs on the managed Linux host. No sudo, package installs, or filesystem writes.
set -u
export LC_ALL=C
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
unset CDPATH
readonly mode=${1:-}
field() { printf '%s' "$1" | base64 -w0; }
line() { local tag=$1; shift; printf '%s' "$tag"; for value in "$@"; do printf '\t%s' "$value"; done; printf '\n'; }
# mountinfo is kernel data, not a scan of the mounted filesystem. Paths remain
# octal-escaped at this stage so whitespace and control characters are harmless.
mount_rows() {
  awk 'NF>=10 { for(i=7;i<NF-2;i++) if($i=="-") { print $1, $3, $5, $(i+1), $(i+2), $2; break } }' /proc/self/mountinfo
}
exact_state() {
  # Reject stacked real mounts. An activated filesystem is permitted on top
  # of one autofs mount only if its parent mount ID proves that relationship.
  awk -v dest="$1" '
    $3==dest && $4=="autofs" { autofs[$1]=1; a++ }
    $3==dest && $4!="autofs" { real++; fs=$4; src=$5; parent=$6 }
    END {
      if(real>1 || a>1 || (real==1 && a==1 && !autofs[parent])) print "ambiguous -";
      else if(real==1) print fs " " src;
      else if(a==1) print "autofs -";
      else print "missing -";
    }'
}
if [[ $mode == guard ]]; then
  target=${2:-}; expected_fs=${3:-}; expected_src=${4:-}
  if [[ ! $target =~ ^/[a-zA-Z0-9._/-]+$ || $target == */ || $target == *//* || /$target/ == */../* || /$target/ == */./* ||
        ! $expected_fs =~ ^[a-zA-Z0-9._-]+$ || $expected_fs == autofs || -z $expected_src ]]; then
    printf '%s\n' 'Usage: probe.sh guard /mount/path fstype expected-source' >&2; exit 64
  fi
  if ! rows=$(mount_rows); then echo 'Mount inventory unavailable' >&2; exit 1; fi
  read -r found_fs found_src <<< "$(exact_state "$target" <<< "$rows")"
  if [[ $found_fs != "$expected_fs" || $found_src != "$expected_src" ]]; then
    printf 'Mount check failed at %s (found %s); refusing to run.\n' "$target" "$found_fs" >&2
    exit 1
  fi
  exit 0
fi

line DISKHEALTH 1 "$mode"
if ! rows=$(mount_rows) || [[ -z $rows ]]; then line STATE inventory_unavailable; line END "$mode"; exit; fi
is_local() {
  case "$1" in ext2|ext3|ext4|xfs|btrfs|zfs|f2fs|bcachefs|jfs|reiserfs|overlay) return 0;; *) return 1;; esac
}
# Select the longest ancestor in the snapshot. At the same path prefer a real
# mount over autofs. This test doesn't touch the candidate path or a remote mount.
covering() {
  awk -v dest="$1" '($3=="/" || dest==$3 || index(dest,$3 "/")==1) { n=length($3); if(n>best || (n==best && ((!real && $4!="autofs") || ($4!="autofs" && $1>=id)))) {best=n; id=$1; fs=$4; real=$4!="autofs"} } END {print fs}'
}
local_path() {
  local path=$1 fs real
  fs=$(covering "$path" <<< "$rows")
  is_local "$fs" || return 1
  [[ ! -L $path ]] || return 1
  real=$(timeout 2s realpath -e -- "$path" 2>/dev/null) || return 1
  [[ $real == "$path" && -d $path ]]
}
# Literal globs for GNU du and find; includes same-device bind mounts (du -x
# by itself does not exclude those). Abort on unusual paths instead of guessing.
nested_mounts() {
  local path=$1 p anchor=${1%/}/
  omits=()
  while read -r _ _ p _ _ _; do
    [[ $p == "$anchor"* && $p != "$path" ]] || continue
    [[ $p =~ ^/[a-zA-Z0-9._,=:@+%/-]+$ ]] || return 1
    omits+=("$p")
    (( ${#omits[@]} <= 1024 )) || return 1
  done <<< "$rows"
  return 0
}
case "$mode" in
  mounts)
    # Only include useful storage, remote and autofs entries, plus exact
    # expected paths supplied by the console. The record cap cannot hide
    # configured mounts, which are emitted separately.
    shift
    for target in "$@"; do
      read -r f s <<< "$(exact_state "$target" <<< "$rows")"
      line EXPECT "$(field "$target")" "$(field "$f")" "$(field "$s")"
    done
    count=0
    while read -r _ _ p f s _; do
      case "$f" in nfs|nfs4|cifs|smb3|sshfs|fuse.sshfs|ceph|glusterfs|fuse.glusterfs|9p|autofs) ;;
        *) is_local "$f" || continue;;
      esac
      ((count+=1))
      if ((count>150)); then line STATE inventory_capped; break; fi
      line MOUNT "$(field "$p")" "$(field "$f")" "$(field "$s")"
    done <<< "$rows"
    ;;
  usage)
    target=${2:-}
    case "$target" in /|/var|/home|/srv) ;; *) line STATE invalid_scope; line END "$mode"; exit;; esac
    if ! local_path "$target" || ! nested_mounts "$target"; then line STATE unsafe_scope; line END "$mode"; exit; fi
    dfline=$(timeout 3s df -B1 --output=size,used,avail,itotal,iused,iavail -- "$target" 2>/dev/null | tail -n 1)
    read -r size used available itotal iused iavail <<< "$dfline"
    if [[ ${size:-} =~ ^[0-9]+$ ]]; then line CAP "$size" "$used" "$available" "$itotal" "$iused" "$iavail"; fi
    opts=()
    for p in "${omits[@]}"; do opts+=("--exclude=$p"); done
    # Only retain the top 10 in memory. The sub-shell returning the du status
    # lets the report explicitly label timeouts or unreadable directories.
    timeout -k 2s 12s du -x -B1 -d1 --null "${opts[@]}" -- "$target" 2>/dev/null |
      (
        declare -a sizes=() paths=()
        while IFS= read -r -d '' row; do
          bytes=${row%%$'\t'*}; path=${row#*$'\t'}
          [[ $bytes =~ ^[0-9]+$ && $path != "$target" ]] || continue
          pos=0
          while ((pos<${#sizes[@]})) && ((bytes<=sizes[pos])); do ((pos+=1)); done
          ((pos<10)) || continue
          sizes=("${sizes[@]:0:pos}" "$bytes" "${sizes[@]:pos}")
          paths=("${paths[@]:0:pos}" "$path" "${paths[@]:pos}")
          sizes=("${sizes[@]:0:10}"); paths=("${paths[@]:0:10}")
        done
        for i in "${!sizes[@]}"; do line DIR "${sizes[i]}" "$(field "${paths[i]}")"; done
      )
    code=${PIPESTATUS[0]}
    if ((code==124 || code==137)); then line STATE timed_out; elif ((code!=0)); then line STATE partial; fi
    ;;
  cleanup)
    preview() {
      local path=$1 group=$2 result code p
      local -a prune=()
      if ! local_path "$path" || ! nested_mounts "$path"; then line CLEAN "$group" - - skipped; return; fi
      for p in "${omits[@]}"; do prune+=(-path "$p" -prune -o); done
      local -a match
      if [[ $group == apt ]]; then match=(-maxdepth 1 -type f -links 1 -name '*.deb' -mtime +7)
      else match=(-maxdepth 3 -type f -links 1 '(' -name '*.log.[0-9]*.gz' -o -name '*.log.[0-9]*.xz' ')' -mtime +30); fi
      # Blocks rather than logical file lengths approximate reclaimed space.
      # Single-link regular files only; no filenames read into Vito for preview.
      result=$(timeout -k 2s 6s find "$path" -xdev "${prune[@]}" "${match[@]}" -printf '%b\n' 2>/dev/null |
        awk '{n++; b+=$1} END {printf "%d %.0f",n,b*512}'; printf ' %s' "${PIPESTATUS[0]}")
      read -r n bytes code <<< "$result"
      if [[ $code == 0 ]]; then line CLEAN "$group" "$n" "$bytes" complete; else line CLEAN "$group" "$n" "$bytes" partial; fi
    }
    preview /var/cache/apt/archives apt
    preview /var/log logs
    ;;
  *) line STATE unsupported;;
esac
line END "$mode"
