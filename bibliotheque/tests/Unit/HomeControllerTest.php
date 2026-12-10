<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Config;
use App\Controller\HomeController;
use flight\Engine;
use flight\Session;
use PHPUnit\Framework\TestCase;

class HomeControllerTest extends TestCase
{
    public function testIndexRendersWelcomeViaEngine(): void
    {
        // render() is a mapped Engine method (via __call), not a real method
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render'])
            ->getMock();

        $app->expects($this->once())
            ->method('render')
            ->with(
                'welcome',
                $this->callback(static function (array $data): bool {
                    return isset($data['env'], $data['debug'], $data['nouvel_inscrit'])
                        && $data['env'] === 'testing'
                        && $data['debug'] === true
                        && $data['nouvel_inscrit'] === true;
                })
            );

        $config = new Config([
            'app' => [
                'env' => 'testing',
                'debug' => true,
            ],
        ]);

        $session = new Session([
            'start_session' => false,
            'test_mode' => true,
        ]);
        $session->set('nouvel_inscrit', true);

        $controller = new HomeController($app, $config, $session);
        $controller->index();

        $this->assertNull($session->get('nouvel_inscrit'));
    }
}
