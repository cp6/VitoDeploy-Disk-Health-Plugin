<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin;

use App\Facades\SSH;
use App\Models\Server;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Throwable;

final class Dashboard
{
    public function show(Request $request, Server $server): Response
    {
        $tab = $request->query('tab');
        $tab = in_array($tab, Report::MODES, true) ? $tab : 'mounts';
        $text = $this->settings($server);
        return response()->view('vito-disk-health::dashboard', [
            'server' => $server,
            'tab' => $tab,
            'text' => $text,
            'expected' => Report::expected($text),
            'report' => Cache::get($this->key($server, $tab)),
            'scopes' => Report::SCOPES,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, Server $server): RedirectResponse
    {
        $text = $request->input('expected') ?? '';
        if (! is_string($text)) {
            return $this->page($server, 'mounts')->with('disk_error', 'The expected mount list must be text.');
        }
        try {
            $mounts = Report::expected($text);
            $lines = [];
            foreach ($mounts as $path => $spec) {
                $lines[] = $path.' '.$spec['type'].' '.$spec['source'];
            }
            $path = $this->path($server);
            File::ensureDirectoryExists(dirname($path), 0700, true);
            File::replace($path, implode("\n", $lines), 0600);
            Cache::forget($this->key($server, 'mounts'));
        } catch (InvalidArgumentException $e) {
            return $this->page($server, 'mounts')->with('disk_error', $e->getMessage());
        } catch (Throwable) {
            return $this->page($server, 'mounts')->with('disk_error', 'Could not save expected mounts.');
        }

        return $this->page($server, 'mounts')->with('disk_status', 'Expected mounts saved. Check mounts to refresh their status.');
    }

    public function inspect(Request $request, Server $server): RedirectResponse
    {
        $mode = $request->input('mode');
        $scope = $request->input('scope');
        abort_unless(in_array($mode, Report::MODES, true), 422);
        abort_if($mode === 'usage' && ! in_array($scope, Report::SCOPES, true), 422);
        $lock = Cache::lock($this->key($server, 'lock'), 90);
        if (! $lock->get()) {
            return $this->page($server, $mode)->with('disk_error', 'A check is already running for this server.');
        }

        try {
            $args = match ($mode) {
                'mounts' => array_keys(Report::expected($this->settings($server))),
                'usage' => [$scope],
                default => [],
            };
            $ssh = SSH::init($server);
            try {
                $output = $ssh->exec(Report::command($mode, $args), timeout: 20);
            } finally {
                $ssh->disconnect();
            }
            $data = Report::parse($mode, $output);
            Cache::put($this->key($server, $mode), [
                'checked_at' => now('UTC')->toIso8601String(),
                'scope' => $mode === 'usage' ? $scope : null,
                'data' => $data,
            ], now()->addMinutes(30));
        } catch (Throwable) {
            return $this->page($server, $mode)->with('disk_error', 'Could not complete the check over SSH. Any displayed result is from an earlier run.');
        } finally {
            $lock->release();
        }

        return $this->page($server, $mode);
    }

    private function settings(Server $server): string
    {
        $path = $this->path($server);
        return is_file($path) ? File::get($path) : '';
    }

    private function path(Server $server): string
    {
        return storage_path('app/vito-disk-health/'.(int) $server->project_id.'/'.(int) $server->id.'.txt');
    }

    private function key(Server $server, string $kind): string
    {
        return 'vito.disk-health.v1:'.$server->project_id.':'.$server->id.':'.$kind;
    }

    private function page(Server $server, string $tab): RedirectResponse
    {
        return redirect()->route(Plugin::PAGE, ['server' => $server, 'tab' => $tab], 303);
    }
}
