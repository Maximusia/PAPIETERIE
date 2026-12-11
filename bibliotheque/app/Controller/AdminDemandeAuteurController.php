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

        // Critères de recherche
        $recherche = trim((string) ($_GET['q'] ?? ''));
        $tri = (string) ($_GET['tri'] ?? 'recent');
        $statut = (string) ($_GET['statut'] ?? 'en_attente');

        // Tri autorisé
        $tris = [
            'recent' => 'demandes_auteur.date_demande DESC',
            'ancien' => 'demandes_auteur.date_demande ASC',
            'nom_asc' => 'utilisateurs.nom COLLATE NOCASE ASC',
            'nom_desc' => 'utilisateurs.nom COLLATE NOCASE DESC'
        ];

        if (!isset($tris[$tri])) {
            $tri = 'recent';
        }

        // Statuts autorisés
        $statuts = ['en_attente', 'acceptee', 'refusee', 'tous'];

        if (!in_array($statut, $statuts, true)) {
            $statut = 'en_attente';
        }

        // Construction des conditions
        $conditions = [];
        $params = [];

        if ($statut !== 'tous') {
            $conditions[] = 'demandes_auteur.statut = ?';
            $params[] = $statut;
        }

        if ($recherche !== '') {
            $conditions[] = '(utilisateurs.nom LIKE ? OR utilisateurs.email LIKE ?)';
            $params[] = '%' . $recherche . '%';
            $params[] = '%' . $recherche . '%';
        }

        $where = count($conditions) > 0
            ? 'WHERE ' . implode(' AND ', $conditions)
            : '';

        // Récupération des demandes filtrées
        $demandes = $this->db->runQuery(
            "SELECT demandes_auteur.id,
                demandes_auteur.statut,
                demandes_auteur.date_demande,
                utilisateurs.nom,
                utilisateurs.email
         FROM demandes_auteur
         INNER JOIN utilisateurs
            ON utilisateurs.id = demandes_auteur.id_utilisateur
         $where
         ORDER BY {$tris[$tri]}, demandes_auteur.id DESC",
            $params
        )->fetchAll();

        // Compteur global des demandes en attente
        $totalEnAttente = (int) $this->db->runQuery(
            "SELECT COUNT(*)
         FROM demandes_auteur
         WHERE statut = 'en_attente'"
        )->fetchColumn();

        $this->app->render('admin/demandes-auteur', [
            'demandes' => $demandes,
            'recherche' => $recherche,
            'tri' => $tri,
            'statut_selectionne' => $statut,
            'total_en_attente' => $totalEnAttente
        ]);
    }

    public function decision(int $id): void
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
