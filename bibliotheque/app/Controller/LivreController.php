<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Livre;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class LivreController
{
    private $app;
    private $db;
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

    
public function apiIndex(): void
{
    $sql = '
        SELECT
            livres.id,
            livres.title,
            livres.content,
            livres.id_auteur,
            utilisateurs.nom AS nom_auteur,
            livres.created_at
        FROM livres
        INNER JOIN utilisateurs
            ON utilisateurs.id = livres.id_auteur
        ORDER BY livres.id ASC
    ';

    $livres = $this->db->runQuery($sql)->fetchAll();

    $this->app->json(
        $livres,
        200,
        true,
        'utf-8',
        JSON_PRETTY_PRINT
    );
}

/**
 * Afficher les détails d'un livre.
 *
 * @param string|int $id
 */
public function apiShow($id): void
{
    $idLivre = (int) $id;

    if ($idLivre <= 0) {
        $this->app->json([
            'error' => 'Identifiant du livre invalide.'
        ], 400);
        return;
    }

    $sql = '
        SELECT
            livres.id,
            livres.title,
            livres.content,
            livres.id_auteur,
            utilisateurs.nom AS nom_auteur,
            livres.created_at,
            livres.updated_at
        FROM livres
        INNER JOIN utilisateurs
            ON utilisateurs.id = livres.id_auteur
        WHERE livres.id = ?
    ';

    $livre = $this->db->runQuery($sql, [$idLivre])->fetch();

    if (!$livre) {
        $this->app->json([
            'error' => 'Livre introuvable.'
        ], 404);
        return;
    }

    $this->app->json([
        'livre' => $livre
    ], 200);
}


public function store(): void
{
    // Récupérer l'utilisateur connecté
    $utilisateur = $this->session->get('utilisateur');

    if (!$utilisateur) {
        $this->app->json([
            'error' => 'Vous devez être connecté.'
        ], 401);
        return;
    }

    // Vérifier le rôle
    if ($utilisateur['role'] !== 'auteur') {
        $this->app->json([
            'error' => 'Seuls les auteurs peuvent créer des livres.'
        ], 403);
        return;
    }

    $data = $this->app->request()->data;

    $title = trim((string) ($data->title ?? ''));
    $content = trim((string) ($data->content ?? ''));

    if ($title === '') {
        $this->app->json([
            'error' => 'Le titre est obligatoire.'
        ], 400);
        return;
    }

    // L'identifiant vient de la session, pas de Postman
    $idAuteur = (int) $utilisateur['id'];

    $this->db->runQuery(
        'INSERT INTO livres
            (title, id_auteur, role_auteur, content)
         VALUES (?, ?, ?, ?)',
        [$title, $idAuteur, 'auteur', $content]
    );

    $this->app->json([
        'message' => 'Livre créé avec succès.',
        'id' => (int) $this->db->lastInsertId(),
        'title' => $title,
        'id_auteur' => $idAuteur
    ], 201);
}


/**
 * Modifier un livre appartenant à un auteur.
 *
 * @param string|int $id
 */
public function update($id): void
{
    $utilisateur = $this->session->get('utilisateur');

    if (!$utilisateur) {
        $this->app->json([
            'error' => 'Vous devez être connecté.'
        ], 401);
        return;
    }

    if ($utilisateur['role'] !== 'auteur') {
        $this->app->json([
            'error' => 'Seuls les auteurs peuvent modifier des livres.'
        ], 403);
        return;
    }

    $idLivre = (int) $id;
    $data = $this->app->request()->data;

    $title = trim((string) ($data->title ?? ''));
    $content = trim((string) ($data->content ?? ''));

    if ($idLivre <= 0 || $title === '') {
        $this->app->json([
            'error' => 'Identifiant et titre obligatoires.'
        ], 400);
        return;
    }

    $idAuteur = (int) $utilisateur['id'];

    // Vérifier que le livre appartient à l'auteur connecté
    $stmt = $this->db->runQuery(
        'SELECT id FROM livres
         WHERE id = ? AND id_auteur = ?',
        [$idLivre, $idAuteur]
    );

    if (!$stmt->fetch()) {
        $this->app->json([
            'error' => 'Livre introuvable ou vous n’en êtes pas l’auteur.'
        ], 403);
        return;
    }

    // Modifier le livre
    $this->db->runQuery(
        'UPDATE livres
         SET title = ?,
             content = ?,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = ? AND id_auteur = ?',
        [$title, $content, $idLivre, $idAuteur]
    );

    $this->app->json([
        'message' => 'Livre modifié avec succès.',
        'id' => $idLivre,
        'title' => $title,
        'content' => $content
    ], 200);
}

/**
 * Supprimer un livre appartenant à un auteur.
 *
 * @param string|int $id
 */
public function delete($id): void
{
    // Récupérer l'utilisateur connecté
    $utilisateur = $this->session->get('utilisateur');

    if (!$utilisateur) {
        $this->app->json([
            'error' => 'Vous devez être connecté.'
        ], 401);
        return;
    }

    // Vérifier le rôle
    if ($utilisateur['role'] !== 'auteur') {
        $this->app->json([
            'error' => 'Seuls les auteurs peuvent supprimer des livres.'
        ], 403);
        return;
    }

    $idLivre = (int) $id;
    $idAuteur = (int) $utilisateur['id'];

    if ($idLivre <= 0) {
        $this->app->json([
            'error' => 'Identifiant du livre invalide.'
        ], 400);
        return;
    }

    // Supprimer uniquement un livre appartenant à l'auteur connecté
    $stmt = $this->db->runQuery(
        'DELETE FROM livres
         WHERE id = ? AND id_auteur = ? AND role_auteur = ?',
        [$idLivre, $idAuteur, 'auteur']
    );

    if ($stmt->rowCount() === 0) {
        $this->app->json([
            'error' => 'Livre introuvable ou vous n’en êtes pas l’auteur.'
        ], 403);
        return;
    }

    $this->app->json([
        'message' => 'Livre supprimé avec succès.',
        'id' => $idLivre
    ], 200);
}

}