<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class DashboardController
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

    public function index(): void
    {
        $user = $this->session->get('utilisateur');

        if (!is_array($user)) {
            $this->app->redirect('/connexion');
            return;
        }

        $compte = $this->db->runQuery(
            'SELECT nom, email, role FROM utilisateurs WHERE id = ?',
            [(int) $user['id']]
        )->fetch();

        if (!$compte) {
            $this->session->clear();
            $this->session->commit();
            $this->app->redirect('/connexion');
            return;
        }

        $user['nom'] = $compte['nom'];
        $user['email'] = $compte['email'];
        $user['role'] = $compte['role'];
        $this->session->set('utilisateur', $user);
        $this->session->commit();

        if ($user['role'] === 'auteur') {
            $this->dashboardAuteur($user);
            return;
        }

        if ($user['role'] === 'lecteur') {
            $this->dashboardLecteur($user);
            return;
        }

        $this->app->halt(403, 'Accès interdit.');
    }

    private function dashboardAuteur(array $user): void
    {
        $idAuteur = (int) $user['id'];

        $nombreLivres = (int) $this->db->runQuery(
            'SELECT COUNT(*) FROM livres WHERE id_auteur = ?',
            [$idAuteur]
        )->fetchColumn();

        $nombreLecteurs = (int) $this->db->runQuery(
            'SELECT COUNT(DISTINCT lectures.id_lecteur)
             FROM lectures
             INNER JOIN lectures_details ON lectures_details.id_lecture = lectures.id
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             WHERE livres.id_auteur = ?',
            [$idAuteur]
        )->fetchColumn();

        $nombreEnCours = (int) $this->db->runQuery(
            "SELECT COUNT(*)
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             WHERE livres.id_auteur = ?
             AND lectures_details.statut = 'en_cours'",
            [$idAuteur]
        )->fetchColumn();

        $nombreTerminees = (int) $this->db->runQuery(
            "SELECT COUNT(*)
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             WHERE livres.id_auteur = ?
             AND lectures_details.statut = 'termine'",
            [$idAuteur]
        )->fetchColumn();

        $nombreAttentes = (int) $this->db->runQuery(
            "SELECT COUNT(*)
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             WHERE livres.id_auteur = ?
             AND lectures_details.statut = 'en_attente'",
            [$idAuteur]
        )->fetchColumn();

        $statistiquesLivres = $this->db->runQuery(
            "SELECT
                livres.id,
                livres.title,
                COUNT(DISTINCT lectures.id_lecteur) AS nombre_lecteurs,
                SUM(CASE WHEN lectures_details.statut = 'en_cours'
                    THEN 1 ELSE 0 END) AS lectures_en_cours,
                SUM(CASE WHEN lectures_details.statut = 'termine'
                    THEN 1 ELSE 0 END) AS lectures_terminees
             FROM livres
             LEFT JOIN lectures_details ON lectures_details.id_livre = livres.id
             LEFT JOIN lectures ON lectures.id = lectures_details.id_lecture
             WHERE livres.id_auteur = ?
             GROUP BY livres.id, livres.title
             ORDER BY nombre_lecteurs DESC, livres.id DESC",
            [$idAuteur]
        )->fetchAll();

        $livrePlusLu = $statistiquesLivres[0] ?? null;

        $this->app->render('dashboard/index', [
            'utilisateur' => $user,
            'type_dashboard' => 'auteur',
            'nombre_livres' => $nombreLivres,
            'nombre_lecteurs' => $nombreLecteurs,
            'nombre_en_cours' => $nombreEnCours,
            'nombre_en_attente' => $nombreAttentes,
            'nombre_terminees' => $nombreTerminees,
            'statistiques_livres' => $statistiquesLivres,
            'livre_plus_lu' => $livrePlusLu
        ]);
    }

    private function dashboardLecteur(array $user): void
    {
        $idLecteur = (int) $user['id'];

        $livresEnCours = $this->db->runQuery(
            "SELECT livres.id, livres.title,
                    utilisateurs.nom AS nom_auteur,
                    lectures_details.updated_at
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             WHERE lectures.id_lecteur = ?
             AND lectures_details.statut = 'en_cours'
             ORDER BY lectures_details.updated_at DESC",
            [$idLecteur]
        )->fetchAll();

        $livresTermines = $this->db->runQuery(
            "SELECT livres.id, livres.title,
                    utilisateurs.nom AS nom_auteur,
                    lectures_details.updated_at
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             WHERE lectures.id_lecteur = ?
             AND lectures_details.statut = 'termine'
             ORDER BY lectures_details.updated_at DESC",
            [$idLecteur]
        )->fetchAll();

        $livresEnAttente = $this->db->runQuery(
            "SELECT livres.id, livres.title,
                    utilisateurs.nom AS nom_auteur,
                    lectures_details.updated_at
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             INNER JOIN livres ON livres.id = lectures_details.id_livre
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             WHERE lectures.id_lecteur = ?
             AND lectures_details.statut = 'en_attente'
             ORDER BY lectures_details.updated_at DESC",
            [$idLecteur]
        )->fetchAll();

        $nombreEnCours = count($livresEnCours);
        $nombreTerminees = count($livresTermines);
        $nombreEnAttente = count($livresEnAttente);
        $totalLectures = $nombreEnCours + $nombreEnAttente + $nombreTerminees;

        $tauxTermine = $totalLectures > 0
            ? round(($nombreTerminees / $totalLectures) * 100)
            : 0;

        $this->app->render('dashboard/index', [
            'utilisateur' => $user,
            'type_dashboard' => 'lecteur',
            'livres_en_cours' => $livresEnCours,
            'livres_termines' => $livresTermines,
            'livres_en_attente' => $livresEnAttente,
            'nombre_en_cours' => $nombreEnCours,
            'nombre_terminees' => $nombreTerminees,
            'nombre_en_attente' => $nombreEnAttente,
            'total_lectures' => $totalLectures,
            'taux_termine' => $tauxTermine
        ]);
    }
}
