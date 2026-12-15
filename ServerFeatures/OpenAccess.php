<?php

namespace App\Vito\Plugins\Wrklst\VitoSshAccess\ServerFeatures;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Wrklst\VitoSshAccess\Urls;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpenAccess extends Action
{
    public function name(): string
    {
        return 'Open';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        // Built without looking anything up: Vito asks every action for its form whenever servers are listed.
        return DynamicForm::make([
            DynamicField::make('about')->alert()->options(['type' => 'info'])
                ->description('Which key may log in as which Linux user of this server, and what is in the accounts. Opens the page of this server.'),
        ]);
    }

    public function handle(Request $request): void
    {
        throw new HttpResponseException(Inertia::location(Urls::inVito($this->server->id)));
    }
}
