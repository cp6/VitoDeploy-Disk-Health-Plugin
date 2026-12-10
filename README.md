# Disk Health & Mounts for Vito Deploy

One independent VitoDeploy server feature for checking expected mounts, finding large directories, and previewing cleanup candidates. No HetrixTools dependency. The plugin does not delete files, elevate privileges, mount disks, or change remote configuration.

## Screenshots

Captured in VitoDeploy with server identifiers, storage sources, and private paths masked.

### Mount guard

View the detected filesystems and distinguish an automount from an active mount.

![Mount guard showing local, automount and NFS entries with identifying details redacted](docs/screenshots/mount-guard.jpg)

### Disk usage

See free space, inode counts, and the largest directories in the selected path.

![Disk usage scan showing capacity, inodes and ranked directory sizes with private paths redacted](docs/screenshots/disk-usage.jpg)

## Install from GitHub

In VitoDeploy, open **Admin > Plugins > Install** and enter https://github.com/cp6/VitoDeploy-Disk-Health-Plugin. Enable **Disk Health & Mounts** under **Installed**, then open the feature from a server's **Features** tab.

## Requirements and manual install

Target: VitoDeploy 4.3.0, a configured Laravel cache, and an existing SSH connection to the managed Linux server. The remote probes use Bash, procfs and standard GNU/Linux utilities. You only need the stock Vito SSH account; don't grant sudo for this plugin. Results are visible only to users who can manage the server (project owners/admins with write access, subject to Vito's policy).

1. Extract the archive so the entry point is **app/Vito/Plugins/Cp6/VitoDeployDiskHealthPlugin/Plugin.php** in the VitoDeploy app. Keep the directory names and case as shown. With the Docker image, put **Cp6/VitoDeployDiskHealthPlugin** in the existing mounted plugins directory used by the app.
2. In VitoDeploy, go to **Admin → Plugins → Discover**, install **Disk Health & Mounts**, then enable it. No Composer packages or migrations are required.
3. Go to **Server → Features → Disk Health & Mounts → Open Disk Health**. The page does not connect until you request a check.

## The three tools

- **Mount guard:** reads the kernel mount table without opening the mount path. Add one expected mount per line, with the exact filesystem type and source from the detected mount table. Example: **/mnt/hdd nfs4 10.0.0.10:/srv/hdd**. An inactive automount is distinguished from a missing entry, conflicting mount stack, and wrong filesystem/source. This is a snapshot of the mount table, not an NFS reachability or write test. Settings are stored per server under **storage/app/vito-disk-health**; back up that VitoDeploy app directory if you want to preserve them.
- **Disk usage:** scans **/**, **/var**, **/home**, or **/srv** on a supported local filesystem. Shows allocated bytes for the ten largest immediate directories, the filesystem's used and available space, and inode counts. Skips nested mounts, including same-device bind mounts. A partial result may omit unreadable paths or work interrupted by the 12-second scan deadline. On-demand scans can cause disk I/O even though they do not write files. Usage and cleanup are not scheduled.
- **Cleanup preview:** estimates allocated bytes in cached APT .deb files older than seven days and compressed, rotated logs older than thirty days. Excludes symlinks, multiply linked files, active logs, journals and database binlogs. Totals are estimates, not promised savings. No cleanup action is provided.

Reports expire from the configured cache after 30 minutes. The page requires the normal Vito web session and CSRF checks. If an SSH refresh fails, the last result is shown with its own timestamp, not replaced with zeroes.

## Fail a backup job if its destination is not mounted

On the **managed backup host**, keep a copy of **scripts/probe.sh** in a directory that the backup job cannot modify. Use the exact filesystem and source from a known-good mount. Put the check immediately before the write, in the same mount namespace as the job. For example:

    /bin/bash /usr/local/libexec/vito-disk-health-probe.sh guard /mnt/hdd nfs4 10.0.0.10:/srv/hdd &&
        /usr/local/bin/run-backup

The guard doesn't trigger an idle automount. It deliberately fails if the real mount isn't already active. Arrange activation separately if needed. A preflight can't guarantee the mount will remain healthy for the duration of a job. For systemd backup services, combine it with **RequiresMountsFor=** and a destination directory that the job cannot write to when the share is absent. This plugin doesn't edit any existing jobs or mounts.

## Test and uninstall

    bash tests/probe.sh
    php tests/report.php

Disable or uninstall the plugin from **Admin → Plugins**. The optional saved expectations remain on the VitoDeploy instance; back them up or remove them separately if no longer needed.
