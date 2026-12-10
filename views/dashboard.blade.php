@php
    use App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin\Plugin;
    use App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin\Report;
    $tabs = ['mounts' => 'Mount guard', 'usage' => 'Disk usage', 'cleanup' => 'Cleanup preview'];
    $data = $report['data'] ?? null;
    $states = [
        'partial' => 'Some paths could not be read. The results may be incomplete.',
        'timed_out' => 'The scan reached its time limit. Results may be incomplete.',
        'inventory_unavailable' => 'The Linux mount inventory could not be read.',
        'inventory_capped' => 'The mount list is capped. Configured expectations are still checked separately.',
        'unsafe_scope' => 'Skipped: this path is not a supported local filesystem, is a symlink, or has a nested mount that cannot safely be excluded.',
        'invalid_scope' => 'Invalid scan location.',
    ];
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $server->name }} · Disk Health &amp; Mounts</title>
<style>
:root{color-scheme:light dark;--bg:#f4f6fb;--fg:#16213a;--muted:#536176;--card:#fff;--line:#d8e1f0;--accent:#3159ce;--warn:#ffe6ad;--wf:#583900}
@media(prefers-color-scheme:dark){:root{--bg:#111827;--fg:#edf3ff;--muted:#b0bbcf;--card:#1c273a;--line:#394764;--accent:#a5b9ff;--warn:#473612;--wf:#ffe09b}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:1rem/1.55 system-ui,sans-serif}
main{width:min(71rem,calc(100% - 2rem));margin:auto;padding:2rem 0 4rem}
a{color:var(--accent)}h1{font-size:clamp(1.75rem,4vw,2.75rem);line-height:1.15;margin:.8rem 0 .25rem}
h2,h3,p{margin:0 0 .65rem}.muted,caption{color:var(--muted)}nav{display:flex;gap:.5rem;flex-wrap:wrap;margin:1.5rem 0}
nav a,button{border:1px solid var(--line);border-radius:.55rem;padding:.5rem .85rem;background:var(--card);color:var(--accent);font:inherit;text-decoration:none}
nav a[aria-current],button{border-color:var(--accent);font-weight:650}button{cursor:pointer}
.panel{margin:1rem 0;background:var(--card);border:1px solid var(--line);border-radius:.8rem;padding:clamp(1rem,3vw,1.6rem)}
.row{display:flex;align-items:center;flex-wrap:wrap;gap:.75rem}textarea,select{background:var(--bg);border:1px solid var(--line);border-radius:.4rem;color:var(--fg);padding:.5rem;font:inherit}
textarea{display:block;width:100%;font-family:monospace;margin:.5rem 0;resize:vertical}.scroll{overflow:auto}
table{width:100%;border-collapse:collapse;text-align:left;font-size:.93rem}th,td{padding:.55rem;border-bottom:1px solid var(--line);vertical-align:top;overflow-wrap:anywhere}
th{white-space:nowrap}.notice{background:var(--warn);color:var(--wf);border-radius:.55rem;padding:.7rem 1rem;margin:.75rem 0}
.metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(9rem,1fr));gap:.6rem;margin:.8rem 0 1.2rem}
.metrics div{border:1px solid var(--line);padding:.65rem;border-radius:.5rem}dd{margin:0;font-weight:700}.result{margin-top:1.1rem}
code{overflow-wrap:anywhere}pre{background:var(--bg);padding:.75rem;border-radius:.45rem;overflow:auto}:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
</style>
</head>
<body><main>
<a href="{{ route('servers.show', ['server' => $server]) }}">← Back to server</a>
<h1>Disk Health &amp; Mounts</h1>
<p class="muted">{{ $server->name }} · Read-only checks on the managed server</p>
<nav aria-label="Disk Health pages">
@foreach ($tabs as $id => $label)
    <a href="{{ route(Plugin::PAGE, ['server' => $server, 'tab' => $id]) }}" @if($id === $tab) aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>
@if (session('disk_error')) <p class="notice" role="alert">{{ session('disk_error') }}</p> @endif
@if (session('disk_status')) <p role="status">{{ session('disk_status') }}</p> @endif
<section class="panel">
    <h2>{{ $tabs[$tab] }}</h2>
    @if ($tab === 'mounts')
        <p>Compare expected filesystem mounts with the kernel’s mount table. This check does not activate automounts or prove that a mounted remote filesystem is responsive.</p>
    @elseif ($tab === 'usage')
        <p>Find the ten biggest immediate directories in a selected local path. The scan skips nested mounts and only sees what the Vito SSH account can read.</p>
    @else
        <p>Estimate space used by old cached packages and rotated, compressed logs. Nothing is deleted.</p>
    @endif
    <form class="row" method="post" action="{{ route('vito-disk-health.inspect', ['server' => $server]) }}">
        @csrf
        <input type="hidden" name="mode" value="{{ $tab }}">
        @if ($tab === 'usage')
            <label for="scope">Scan location</label>
            <select id="scope" name="scope">
                @foreach ($scopes as $scope)
                    <option @selected(($report['scope'] ?? '/') === $scope)>{{ $scope }}</option>
                @endforeach
            </select>
        @endif
        <button type="submit">{{ ['mounts' => 'Check mounts', 'usage' => 'Scan usage', 'cleanup' => 'Preview cleanup'][$tab] }}</button>
    </form>
    @if ($report)
        <p class="muted result">Checked {{ $report['checked_at'] }}. Results expire after 30 minutes.</p>
        @foreach ($data['states'] as $state)
            <p class="notice">{{ $states[$state] }}</p>
        @endforeach
    @endif
    @if ($tab === 'mounts')
        @if ($expected)
            <div class="scroll"><table>
                <thead><tr><th>Expected path</th><th>Status</th><th>Expected type and source</th><th>Observed type and source</th></tr></thead>
                <tbody>
                @foreach ($expected as $path => $entry)
                    @php($actual = $data['expected'][$path] ?? null)
                    <tr><td><code>{{ $path }}</code></td><td>{{ Report::mountStatus($actual, $entry) }}</td>
                    <td><code>{{ $entry['type'] }} {{ $entry['source'] }}</code></td>
                    <td><code>{{ $actual ? $actual['type'].' '.$actual['source'] : '—' }}</code></td></tr>
                @endforeach
                </tbody>
            </table></div>
        @else
            <p class="muted result">No expected mounts configured for this server.</p>
        @endif
        @if ($data && $data['mounts'])
            <h3 class="result">Detected mounts</h3>
            <div class="scroll"><table>
                <thead><tr><th>Path</th><th>Filesystem</th><th>Source</th></tr></thead>
                <tbody>@foreach ($data['mounts'] as $entry)
                    <tr><td><code>{{ $entry['path'] }}</code></td><td>{{ $entry['type'] }}</td><td><code>{{ $entry['source'] }}</code></td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
    @elseif ($tab === 'usage' && $data)
        <h3 class="result">Results for <code>{{ $report['scope'] }}</code></h3>
        @if ($data['capacity'])
            @php([$total, $used, $available, $inodes, $iused, $ifree] = $data['capacity'])
            <dl class="metrics">
                <div><dt>Used / capacity</dt><dd>{{ Report::bytes($used) }} / {{ Report::bytes($total) }}</dd></div>
                <div><dt>Available</dt><dd>{{ Report::bytes($available) }}</dd></div>
                <div><dt>Free inodes</dt><dd>{{ $ifree === null ? 'Unknown' : number_format($ifree) }}</dd></div>
                <div><dt>Used inodes</dt><dd>{{ $iused === null || $inodes === null || $inodes === 0 ? 'Unknown' : number_format($iused).' / '.number_format($inodes) }}</dd></div>
            </dl>
        @endif
        @if ($data['directories'])
            <div class="scroll"><table><thead><tr><th>Directory</th><th>Allocated space</th></tr></thead>
                <tbody>@foreach ($data['directories'] as $dir)
                    <tr><td><code>{{ $dir['path'] }}</code></td><td>{{ Report::bytes($dir['bytes']) }}</td></tr>
                @endforeach</tbody></table></div>
        @else
            <p class="muted">No directory sizes returned.</p>
        @endif
    @elseif ($tab === 'cleanup')
        @php($labels = ['apt' => 'Cached APT packages (older than 7 days)', 'logs' => 'Rotated .gz/.xz logs (older than 30 days)'])
        @if ($data && $data['cleanup'])
            <div class="scroll result"><table><thead><tr><th>Candidate group</th><th>Files</th><th>Allocated space</th><th>Scan status</th></tr></thead>
                <tbody>@foreach ($data['cleanup'] as $group => $entry)
                    <tr><td>{{ $labels[$group] }}</td><td>{{ $entry['count'] === null ? '—' : number_format($entry['count']) }}</td>
                        <td>{{ Report::bytes($entry['bytes']) }}</td><td>{{ ['complete' => 'Complete', 'partial' => 'Partial', 'skipped' => 'Skipped'][$entry['status']] }}</td></tr>
                @endforeach</tbody></table></div>
        @endif
        <p class="muted result">Allocated bytes are an estimate, not guaranteed savings. Retention policies still apply. MySQL binlogs, active logs, journals, and application files are not cleanup candidates.</p>
    @endif
</section>
@if ($tab === 'mounts')
<section class="panel">
    <h2>Expected mounts</h2>
    <p class="muted">One line per mount: exact path, filesystem type, and source. Copy the values from the detected mount table.</p>
    <form method="post" action="{{ route('vito-disk-health.save', ['server' => $server]) }}">
        @csrf
        <label for="expected">Mounts to check</label>
        <textarea id="expected" name="expected" rows="4" maxlength="4096" placeholder="/mnt/hdd nfs4 10.0.0.10:/srv/hdd">{{ $text }}</textarea>
        <button type="submit">Save expected mounts</button>
    </form>
    <h3 class="result">Backup preflight</h3>
    <p class="muted">The bundled <code>scripts/probe.sh guard</code> exits nonzero if a mount is missing, waiting for automount, ambiguous, or has the wrong source. Add it to your job on the backup host if you want the job to stop on a failed check. This plugin does not change any backup jobs.</p>
</section>
@endif
</main></body>
</html>
