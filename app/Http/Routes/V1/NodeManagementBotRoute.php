<?php

namespace App\Http\Routes\V1;

use App\Http\Controllers\V1\NodeManagementBotController;
use App\Http\Middleware\NodeManagementBotToken;
use Illuminate\Contracts\Routing\Registrar;

class NodeManagementBotRoute
{
    public function map(Registrar $router): void
    {
        $router->group([
            'prefix' => 'node-management-bot',
            'middleware' => [NodeManagementBotToken::class, 'throttle:node-management-bot'],
            'where' => ['id' => '[1-9][0-9]{0,17}'],
        ], function ($router) {
            $router->get('options', [NodeManagementBotController::class, 'options']);
            $router->get('nodes', [NodeManagementBotController::class, 'index']);
            $router->get('nodes/{id}', [NodeManagementBotController::class, 'show']);
            $router->post('nodes', [NodeManagementBotController::class, 'save']);
            $router->patch('nodes/{id}', [NodeManagementBotController::class, 'save']);
        });
    }
}
