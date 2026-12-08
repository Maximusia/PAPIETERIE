<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class DemandeAuteurController
{
    private Engine $app;
    private SimplePdo $db;
    private Session $session;

    public function __construct(
        Engine $app,
        SimplePdo $db,
        Session $session
    ) {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    private function utilisateur(): ?array
    {
        $user = $this->session->get('utilisateur');

        return is_array($user) ? $user : null;
    }

    private function exigerLecteur(): ?array
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return null;
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            $this->app->halt(
                403,
                'Cette page est réservée aux lecteurs.'
            );
            return null;
        }

        return $user;
    }

    private function verifierCsrf(): void
    {
        $data = $this->app->request()->data;
        $token = (string) ($data->csrf_token ?? '');
        $sessionToken = $this->session->get('csrf_token');

        if (
            !is_string($sessionToken) ||
            $sessionToken === '' ||
            !hash_equals($sessionToken, $token)
        ) {
            $this->app->halt(403, 'Requête non autorisée.');
            exit;
        }
    }

    private function definirMessage(
        string $type,
        string $message
    ): void {
        $this->session->set('flash', [
            'type' => $type,
            'message' => $message
        ]);

        $this->session->commit();
    }

    public function index(): void
    {
        $user = $this->exigerLecteur();

        if ($user === null) {
            return;
        }

        $demande = $this->db->runQuery(
            'SELECT id, statut, date_demande, date_decision
             FROM demandes_auteur
             WHERE id_utilisateur = ?
             ORDER BY id DESC
             LIMIT 1',
            [(int) $user['id']]
        )->fetch();

        $this->app->render('demandes-auteur/index', [
            'demande' => $demande ?: null
        ]);
    }

    public function envoyer(): void
    {
        $user = $this->exigerLecteur();

        if ($user === null) {
            return;
        }

        $this->verifierCsrf();

        $enAttente = $this->db->runQuery(
            "SELECT id
             FROM demandes_auteur
             WHERE id_utilisateur = ?
             AND statut = 'en_attente'",
            [(int) $user['id']]
        )->fetch();

        if ($enAttente) {
            $this->definirMessage(
                'error',
                'Vous avez déjà une demande en attente.'
            );

            $this->app->redirect('/demande-auteur');
            return;
        }

        $this->db->runQuery(
            "INSERT INTO demandes_auteur (id_utilisateur)
             VALUES (?)",
            [(int) $user['id']]
        );

        $this->definirMessage(
            'success',
            'Votre demande pour devenir auteur a été envoyée.'
        );

        $this->app->redirect('/demande-auteur');
    }
}
