<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine<object> $app
 * @var \App\Utils\Config $config
 */

use App\Controller\HomeController;
use App\Controller\PostController;
use App\Controller\UtilisateurController;
use App\Controller\LivreController;
use App\Controller\LivrePageController;
use App\Controller\DashboardController;
use App\Controller\ProfilController;
use App\Controller\AdminDemandeAuteurController;
use App\Controller\CommandeController;
use App\Middleware\SecurityHeadersMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) use ($config) {
    $router->get('/', [HomeController::class, 'index']);
    $router->get('/inscription', [UtilisateurController::class, 'registerPage']);
    $router->post('/inscription', [UtilisateurController::class, 'registerSubmit']);
    $router->get('/connexion', [UtilisateurController::class, 'loginPage']);
    $router->post('/connexion', [UtilisateurController::class, 'loginSubmit']);
    $router->post('/deconnexion', [UtilisateurController::class, 'logoutSubmit']);
    $router->get('/livres', [LivrePageController::class, 'index']);
    $router->get('/livres/nouveau', [LivrePageController::class, 'createPage']);
    $router->post('/livres', [LivrePageController::class, 'store']);
    $router->get('/mes-livres', [LivrePageController::class, 'mesLivres']);
    $router->get('/livres/@id:[0-9]+', [LivrePageController::class, 'show']);
    $router->get('/livres/@id:[0-9]+/modifier', [LivrePageController::class, 'editPage']);
    $router->post('/livres/@id:[0-9]+/modifier', [LivrePageController::class, 'update']);
    $router->post('/livres/@id:[0-9]+/supprimer', [LivrePageController::class, 'delete']);
    $router->get('/tableau-de-bord', [DashboardController::class, 'index']);
    $router->post(
        '/livres/@id:[0-9]+/commencer',
        [LivrePageController::class, 'commencer']
    );
    $router->get('/profil', [ProfilController::class, 'index']);

    $router->post('/profil/modifier', [ProfilController::class, 'modifier']);
    $router->post('/profil/mot-de-passe', [ProfilController::class, 'modifierMotDePasse']);

    $router->post('/livres/@id:[0-9]+/terminer', [LivrePageController::class, 'terminer']);

    $router->get('/admin/demandes-auteur', [AdminDemandeAuteurController::class, 'index']);
    $router->post('/admin/demandes-auteur/@id:[0-9]+', [AdminDemandeAuteurController::class, 'decision']);


    if (DatabaseFactory::isEnabled($config)) {
        $router->get('/posts', [PostController::class, 'index']);
        $router->get('/posts/@id:[0-9]+', [PostController::class, 'show']);
        $router->get('/commandes', [CommandeController::class, 'page']);

        $router->group('/api', function (Router $router) {
            $router->get('/posts', [PostController::class, 'apiIndex']);
            $router->get('/posts/@id:[0-9]+', [PostController::class, 'apiShow']);
            $router->get('/utilisateurs', [UtilisateurController::class, 'apiIndex']);
            $router->post('/utilisateurs', [UtilisateurController::class, 'store']);
            $router->post('/login', [UtilisateurController::class, 'login']);
            $router->get('/me', [UtilisateurController::class, 'me']);
            $router->post('/logout', [UtilisateurController::class, 'logout']);
            $router->get('/livres', [LivreController::class, 'apiIndex']);
            $router->post('/livres', [LivreController::class, 'store']);
            $router->put('/livres/@id:[0-9]+', [LivreController::class, 'update']);
            $router->delete('/livres/@id:[0-9]+', [LivreController::class, 'delete']);
            $router->get('/livres/@id:[0-9]+', [LivreController::class, 'apiShow']);
            $router->get('/commandes', [CommandeController::class, 'apiIndex']);
            $router->get('/commandes/@id:[0-9]+', [CommandeController::class, 'apiShow']);
            $router->put('/commandes/@id:[0-9]+/statut', [CommandeController::class, 'updateStatus']);
            $router->post('/commandes/@id:[0-9]+/annuler', [CommandeController::class, 'cancel']);
            $router->post('/commandes', [CommandeController::class, 'store']);
            $router->put('/commandes/@id:[0-9]+/lignes', [CommandeController::class, 'updateLine']);
            $router->delete('/commandes/@id:[0-9]+/lignes/@idLivre:[0-9]+', [CommandeController::class, 'deleteLine']);
        });
    }
}, [SecurityHeadersMiddleware::class]);

$router->get('/livres/@id:[0-9]+/telecharger', [LivrePageController::class, 'telecharger']);
