<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class LivrePageController
{
    private Engine $app;
    private SimplePdo $db;
    private Session $session;

    public function __construct(Engine $app, SimplePdo $db, Session $session)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    private function utilisateur(): ?array
    {
        $user = $this->session->get('utilisateur');
        return is_array($user) ? $user : null;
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

    private function exigerAuteur(): ?array
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            exit;
        }

        if (($user['role'] ?? '') !== 'auteur') {
            $this->afficherErreur(
                403,
                'Accès interdit',
                'Cette action est réservée aux auteurs.'
            );

            return null;
        }

        return $user;
    }
    

    public function index(): void
    {
        $query = trim((string) ($_GET['q'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 5;
        $offset = ($page - 1) * $perPage;

        $where = '';
        $params = [];

        if ($query !== '') {
            $where = 'WHERE livres.title LIKE ? OR utilisateurs.nom LIKE ?';
            $params = ['%' . $query . '%', '%' . $query . '%'];
        }

        $total = (int) $this->db->runQuery(
            'SELECT COUNT(*) FROM livres
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             ' . $where,
            $params
        )->fetchColumn();

        $livres = $this->db->runQuery(
            'SELECT livres.id, livres.title, livres.content,
                    livres.id_auteur, livres.created_at,
                    utilisateurs.nom AS nom_auteur
             FROM livres
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             ' . $where . '
             ORDER BY livres.created_at DESC
             LIMIT ? OFFSET ?',
            array_merge($params, [$perPage, $offset])
        )->fetchAll();

        $this->app->render('livres/index', [
            'livres' => $livres,
            'recherche' => $query,
            'page' => $page,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'utilisateur' => $this->utilisateur()
        ]);
    }

    
    public function show($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT livres.*, utilisateurs.nom AS nom_auteur
            FROM livres
            INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
            WHERE livres.id = ?',
            [(int) $id]
        )->fetch();

        if (!$livre) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        $user = $this->utilisateur();
        $lecture = null;

        if ($user && ($user['role'] ?? '') === 'lecteur') {
            $lecture = $this->db->runQuery(
                'SELECT * FROM lectures
                WHERE id_lecteur = ? AND id_livre = ?',
                [(int) $user['id'], (int) $id]
            )->fetch() ?: null;
        }

        $this->app->render('livres/show', [
            'livre' => $livre,
            'utilisateur' => $user,
            'lecture' => $lecture,
            'est_auteur' => $user
                && ($user['role'] ?? '') === 'auteur'
                && (int) $user['id'] === (int) $livre['id_auteur']
        ]);
    }

    public function createPage(): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

        $this->app->render('livres/form', [
            'livre' => null,
            'action' => '/livres'
        ]);
    }

    public function store(): void
    {
        $user = $this->exigerAuteur();
        if ($user === null) {
            return;
        }
        $this->verifierCsrf();

        $data = $this->app->request()->data;
        $title = trim((string) ($data->title ?? ''));
        $content = trim((string) ($data->content ?? ''));

        if ($title === '') {
            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content
                ],
                'action' => '/livres',
                'erreur' => 'Le titre est obligatoire.'
            ]);
            return;
        }

        $this->db->runQuery(
            'INSERT INTO livres (title, id_auteur, role_auteur, content)
             VALUES (?, ?, ?, ?)',
            [$title, (int) $user['id'], 'auteur', $content]
        );

        $this->definirMessage('success', 'Le livre a été créé avec succès.');
        $this->app->redirect('/livres');
    }

    public function editPage($id): void
    {
        $user = $this->exigerAuteur();
        if ($user === null) {
            return;
        }

        $livre = $this->db->runQuery(
            'SELECT * FROM livres WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livre) {
            $this->app->halt(404, 'Livre introuvable ou accès refusé.');
            return;
        }

        $this->app->render('livres/form', [
            'livre' => $livre,
            'action' => '/livres/' . (int) $id . '/modifier'
        ]);
    }

    public function update($id): void
    {
        $user = $this->exigerAuteur();
        if ($user === null) {
            return;
        }
        $this->verifierCsrf();

        $data = $this->app->request()->data;
        $title = trim((string) ($data->title ?? ''));
        $content = trim((string) ($data->content ?? ''));

        if ($title === '') {
            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content
                ],
                'action' => '/livres',
                'erreur' => 'Le titre est obligatoire.'
            ]);
            return;
        }

        $stmt = $this->db->runQuery(
            'UPDATE livres
             SET title = ?, content = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND id_auteur = ?',
            [$title, $content, (int) $id, (int) $user['id']]
        );

        if ($stmt->rowCount() === 0) {
            $exists = $this->db->runQuery(
                'SELECT id FROM livres WHERE id = ? AND id_auteur = ?',
                [(int) $id, (int) $user['id']]
            )->fetch();

            if (!$exists) {
                $this->app->halt(404, 'Livre introuvable.');
                return;
            }
        }
        $this->definirMessage('success', 'Le livre a été modifié avec succès.');
        $this->app->redirect('/livres/' . (int) $id);
    }

    public function delete($id): void
    {
        $user = $this->exigerAuteur();
        if ($user === null) {
            return;
        }
        $this->verifierCsrf();
        $data = $this->app->request()->data;

        if (($data->confirmation ?? '') !== 'oui') {
            $this->app->halt(400, 'Veuillez confirmer la suppression.');
            return;
        }

        $stmt = $this->db->runQuery(
            'DELETE FROM livres WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        );

        if ($stmt->rowCount() === 0) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }
        $this->definirMessage('success', 'Le livre a été supprimé avec succès.');
        $this->app->redirect('/livres');
    }


    public function commencer($id): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            $this->afficherErreur(
                403,
                'Accès interdit',
                'Seuls les lecteurs peuvent commencer une lecture.'
            );
            return;
        }

        $this->verifierCsrf();

        $livre = $this->db->runQuery(
            'SELECT id FROM livres WHERE id = ?',
            [(int) $id]
        )->fetch();

        if (!$livre) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        $this->db->runQuery(
            "INSERT OR IGNORE INTO lectures (id_lecteur, id_livre, statut)
            VALUES (?, ?, 'en_cours')",
            [(int) $user['id'], (int) $id]
        );

        $this->definirMessage('success', 'Lecture commencée avec succès.');
        $this->app->redirect('/livres/' . (int) $id);
    }


    public function terminer($id): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            $this->afficherErreur(
                403,
                'Accès interdit',
                'Seuls les lecteurs peuvent terminer une lecture.'
            );
            return;
        }

        $this->verifierCsrf();

        $stmt = $this->db->runQuery(
            "UPDATE lectures
            SET statut = 'termine', updated_at = CURRENT_TIMESTAMP
            WHERE id_lecteur = ? AND id_livre = ?",
            [(int) $user['id'], (int) $id]
        );

        if ($stmt->rowCount() === 0) {
            $lecture = $this->db->runQuery(
                'SELECT id FROM lectures
                WHERE id_lecteur = ? AND id_livre = ?',
                [(int) $user['id'], (int) $id]
            )->fetch();

            if (!$lecture) {
                $this->app->halt(404, 'Lecture introuvable.');
                return;
            }
        }

        $this->definirMessage('success', 'Livre marqué comme terminé.');
        $this->app->redirect('/livres/' . (int) $id);
    }

    private function definirMessage(string $type, string $message): void
    {
        $this->session->set('flash', [
            'type' => $type,
            'message' => $message
        ]);

        $this->session->commit();
    }

    private function afficherErreur(int $code, string $titre, string $message): void
    {
        $this->app->response()->status($code);

        $this->app->render('errors/error', [
            'code' => $code,
            'titre' => $titre,
            'message' => $message
        ]);
    }
}
