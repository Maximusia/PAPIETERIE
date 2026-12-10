<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Config;
use flight\Engine;
use flight\Session;

/**
 * Welcome page controller — canonical controller example for the skeleton.
 *
 * No Flight:: facade. No $_ENV. Inject what you need.
 */
class HomeController
{
    /** @var Engine<object> */
    private $app;

    /** @var Config */
    private $config;

    private Session $session;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app, Config $config, Session $session)
    {
        $this->app = $app;
        $this->config = $config;
        $this->session = $session;
    }

    public function index(): void
    {
        $nouvelInscrit = (bool) $this->session->get('nouvel_inscrit');

        // Consommé une seule fois : le prochain affichage sera normal.
        $this->session->delete('nouvel_inscrit');
        $this->session->commit();

        $this->app->render('welcome', [
            'env' => $this->config->env(),
            'debug' => $this->config->isDebug(),
            'nouvel_inscrit' => $nouvelInscrit,
        ]);
    }
}
