<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class AdminDemandeAuteurController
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

    private function exigerAdministrateur(): bool
    {
        $user = $this->session->get('utilisateur');

        if (!is_array($user)) {
            $this->app->redirect('/connexion');
            return false;
        }

        if (($user['role'] ?? '') !== 'administrateur') {
            $this->app->halt(
                403,
                'Accès réservé aux administrateurs.'
            );
            return false;
        }

        return true;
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
        if (!$this->exigerAdministrateur()) {
            return;
        }

        $demandes = $this->db->runQuery(
            "SELECT demandes_auteur.id,
                    demandes_auteur.statut,
                    demandes_auteur.date_demande,
                    utilisateurs.nom,
                    utilisateurs.email
             FROM demandes_auteur
             INNER JOIN utilisateurs
                ON utilisateurs.id = demandes_auteur.id_utilisateur
             WHERE demandes_auteur.statut = 'en_attente'
             ORDER BY demandes_auteur.date_demande ASC"
        )->fetchAll();

        $this->app->render('admin/demandes-auteur', [
            'demandes' => $demandes
        ]);
    }

    public function decision($id): void
    {
        if (!$this->exigerAdministrateur()) {
            return;
        }

        $this->verifierCsrf();

        $data = $this->app->request()->data;
        $decision = (string) ($data->decision ?? '');

        if (!in_array($decision, ['acceptee', 'refusee'], true)) {
            $this->app->halt(400, 'Décision invalide.');
            return;
        }

        $demande = $this->db->runQuery(
            "SELECT id_utilisateur
             FROM demandes_auteur
             WHERE id = ? AND statut = 'en_attente'",
            [(int) $id]
        )->fetch();

        if (!$demande) {
            $this->definirMessage(
                'error',
                'Cette demande est introuvable ou déjà traitée.'
            );

            $this->app->redirect('/admin/demandes-auteur');
            return;
        }

        if ($decision === 'acceptee') {
            $this->db->runQuery(
                "UPDATE utilisateurs
                 SET role = 'auteur'
                 WHERE id = ? AND role = 'lecteur'",
                [(int) $demande['id_utilisateur']]
            );
        }

        $this->db->runQuery(
            "UPDATE demandes_auteur
             SET statut = ?,
                 date_decision = CURRENT_TIMESTAMP
             WHERE id = ? AND statut = 'en_attente'",
            [$decision, (int) $id]
        );

        $message = $decision === 'acceptee'
            ? 'Demande acceptée. Le compte est maintenant auteur.'
            : 'Demande refusée.';

        $this->definirMessage('success', $message);

        $this->app->redirect('/admin/demandes-auteur');
    }
}
