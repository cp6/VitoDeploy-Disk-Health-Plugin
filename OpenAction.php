<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Cp6\VitoDeployDiskHealthPlugin;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class OpenAction extends Action
{
    public function name(): string
    {
        return 'view';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): DynamicForm
    {
        return DynamicForm::make([
            DynamicField::make('dashboard')->alert()
                ->description('Inspect mount state and space usage without making changes to this server.')
                ->link('Open Disk Health', $this->url()),
        ]);
    }

    public function handle(Request $request): void
    {
        abort_unless($request->user()?->can('manage', $this->server), 403);
        throw new HttpResponseException(Inertia::location($this->url()));
    }

    private function url(): string
    {
        return route(Plugin::PAGE, ['server' => $this->server]);
    }
}
