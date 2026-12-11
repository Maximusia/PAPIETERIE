<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use flight\net\UploadedFile;
use RuntimeException;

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

    /**
     * Liste des livres avec recherche, filtres (catégorie, date, statut) et pagination.
     */
    public function index(): void
    {
        $requestQuery = $this->app->request()->query;
        $query = trim((string) ($requestQuery->q ?? ''));
        $categorieId = !empty($requestQuery->categorie)
            ? (int) $requestQuery->categorie
            : null;
        $dateFiltre = trim((string) ($requestQuery->date ?? ''));
        $statutFiltre = trim((string) ($requestQuery->statut ?? ''));

        $page = max(1, (int) ($requestQuery->page ?? 1));
        $perPage = 6;
        $offset = ($page - 1) * $perPage;

        $user = $this->utilisateur();

        $whereConditions = [];
        $params = [];

        // 1. Recherche par titre ou auteur
        if ($query !== '') {
            $whereConditions[] = '(livres.title LIKE ? OR utilisateurs.nom LIKE ?)';
            $params[] = '%' . $query . '%';
            $params[] = '%' . $query . '%';
        }

        // 2. Filtre par catégorie
        if ($categorieId !== null) {
            $whereConditions[] = 'livres.id_categorie = ?';
            $params[] = $categorieId;
        }

        // 3. Filtre par date (année) - On utilise substr pour une meilleure compatibilité avec SQLite
        $driver = strtolower((string) $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $dateExpression = $driver === 'mysql'
            ? 'YEAR(livres.created_at)' 
            : "strftime('%Y', livres.created_at)";

        if ($dateFiltre !== '' && ctype_digit($dateFiltre)) {
            $whereConditions[] = $dateExpression . ' = ?';
            $params[] = $dateFiltre;
        }

        // 4. Filtre par statut (uniquement pour les lecteurs connectés)
        $leftJoinLectures = '';
        $joinLecturesParams = [];
        // Par défaut, on n'affiche pas de statut de lecture (NULL)
        $selectStatutLecture = 'NULL AS statut_lecture';

        if ($user && $user['role'] === 'lecteur') {
            $selectStatutLecture = 'lectures_details.statut AS statut_lecture';
            $leftJoinLectures = 'LEFT JOIN lectures_details ON lectures_details.id_livre = livres.id
                                 LEFT JOIN lectures ON lectures.id = lectures_details.id_lecture
                                                 AND lectures.id_lecteur = ?';
            $joinLecturesParams[] = (int) $user['id'];

            if ($statutFiltre === 'non_commence') {
                $whereConditions[] = 'lectures_details.id IS NULL';
            } elseif ($statutFiltre === 'en_cours') {
                $whereConditions[] = "lectures_details.statut = 'en_cours'";
            } elseif ($statutFiltre === 'en_attente') {
                $whereConditions[] = "lectures_details.statut = 'en_attente'";
            } elseif ($statutFiltre === 'termine') {
                $whereConditions[] = "lectures_details.statut = 'termine'";
            }
        }

        $where = '';
        if (!empty($whereConditions)) {
            $where = 'WHERE ' . implode(' AND ', $whereConditions);
        }

        // Compter le total pour la pagination
        $total = (int) $this->db->runQuery(
            'SELECT COUNT(*) FROM livres
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             ' . $leftJoinLectures . '
             ' . $where,
            array_merge($joinLecturesParams, $params)
        )->fetchColumn();

        // Récupérer les livres
        $livres = $this->db->runQuery(
            'SELECT livres.id, livres.title, livres.content,
                    livres.id_auteur, livres.created_at,
                    utilisateurs.nom AS nom_auteur,
                    categories.nom AS nom_categorie,
                    ' . $selectStatutLecture . '
             FROM livres
             INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
             LEFT JOIN categories ON categories.id = livres.id_categorie
             ' . $leftJoinLectures . '
             ' . $where . '
             ORDER BY livres.created_at DESC
             LIMIT ? OFFSET ?',
            array_merge($joinLecturesParams, $params, [$perPage, $offset])
        )->fetchAll();

        // Récupérer les catégories pour le filtre
        $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();

        // Récupérer les années disponibles pour le filtre de date
        $driver = strtolower((string) $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $anneeExpression = $driver === 'mysql'
            ? 'YEAR(created_at)'
            : "strftime('%Y', created_at)";
        $annees = $this->db->runQuery(
            'SELECT DISTINCT ' . $anneeExpression . ' AS annee
             FROM livres
             WHERE created_at IS NOT NULL
             ORDER BY annee DESC'
        )->fetchAll();

        $this->app->render('livres/index', [
            'livres' => $livres,
            'categories' => $categories,
            'annees' => $annees,
            'recherche' => $query,
            'categorie_selectionnee' => $categorieId,
            'date_selectionnee' => $dateFiltre,
            'statut_selectionne' => $statutFiltre,
            'page' => $page,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'utilisateur' => $user
        ]);
    }

    /**
     * Afficher le détail d'un livre.
     */
    public function show($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT livres.*, utilisateurs.nom AS nom_auteur, categories.nom AS nom_categorie
            FROM livres
            INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
            LEFT JOIN categories ON categories.id = livres.id_categorie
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
                'SELECT lectures_details.*
                 FROM lectures_details
                 INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
                 WHERE lectures.id_lecteur = ? AND lectures_details.id_livre = ?',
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

        $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();

        $this->app->render('livres/form', [
            'livre' => null,
            'action' => '/livres',
            'categories' => $categories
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
        $idCategorie = !empty($data->id_categorie) ? (int) $data->id_categorie : null;

        if ($title === '') {
            $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();
            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content,
                    'id_categorie' => $idCategorie
                ],
                'action' => '/livres',
                'categories' => $categories,
                'erreur' => 'Le titre est obligatoire.'
            ]);
            return;
        }

        try {
            $fichierLivre = $this->enregistrerFichierLivre();
        } catch (RuntimeException $e) {
            $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();
            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content,
                    'id_categorie' => $idCategorie
                ],
                'action' => '/livres',
                'categories' => $categories,
                'erreur' => $e->getMessage()
            ]);
            return;
        }

        $this->db->runQuery(
            'INSERT INTO livres (title, id_auteur, role_auteur, content, fichier_livre, id_categorie)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$title, (int) $user['id'], 'auteur', $content, $fichierLivre, $idCategorie]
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

        $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();

        $this->app->render('livres/form', [
            'livre' => $livre,
            'action' => '/livres/' . (int) $id . '/modifier',
            'categories' => $categories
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
        $idCategorie = !empty($data->id_categorie) ? (int) $data->id_categorie : null;

        if ($title === '') {
            $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();
            $this->app->render('livres/form', [
                'livre' => [
                    'id' => (int) $id,
                    'title' => $title,
                    'content' => $content,
                    'id_categorie' => $idCategorie
                ],
                'action' => '/livres/' . (int) $id . '/modifier',
                'categories' => $categories,
                'erreur' => 'Le titre est obligatoire.'
            ]);
            return;
        }

        $livreActuel = $this->db->runQuery(
            'SELECT fichier_livre FROM livres WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livreActuel) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        try {
            $nouveauFichier = $this->enregistrerFichierLivre();
        } catch (RuntimeException $e) {
            $categories = $this->db->runQuery('SELECT id, nom FROM categories ORDER BY nom ASC')->fetchAll();
            $livreActuel['title'] = $title;
            $livreActuel['content'] = $content;
            $livreActuel['id_categorie'] = $idCategorie;
            $livreActuel['id'] = (int) $id;

            $this->app->render('livres/form', [
                'livre' => $livreActuel,
                'action' => '/livres/' . (int) $id . '/modifier',
                'categories' => $categories,
                'erreur' => $e->getMessage()
            ]);
            return;
        }

        $ancienFichier = !empty($livreActuel['fichier_livre'])
            ? (string) $livreActuel['fichier_livre']
            : null;
        $fichierLivre = $nouveauFichier ?? $ancienFichier;

        $this->db->runQuery(
            'UPDATE livres
             SET title = ?, content = ?, updated_at = CURRENT_TIMESTAMP, fichier_livre = ?, id_categorie = ?
             WHERE id = ? AND id_auteur = ?',
            [$title, $content, $fichierLivre, $idCategorie, (int) $id, (int) $user['id']]
        );

        if ($nouveauFichier !== null && $ancienFichier !== null) {
            $this->supprimerFichierLivre($ancienFichier);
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

        $livre = $this->db->runQuery(
            'SELECT fichier_livre FROM livres WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livre) {
            $this->app->halt(404, 'Livre introuvable.');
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

        $this->supprimerFichierLivre(
            !empty($livre['fichier_livre']) ? (string) $livre['fichier_livre'] : null
        );

        $this->definirMessage('success', 'Le livre a été supprimé avec succès.');
        $this->app->redirect('/mes-livres');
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

        $lecture = $this->db->runQuery(
            "SELECT id FROM lectures
             WHERE id_lecteur = ? AND statut IN ('en_cours', 'en_attente')
             ORDER BY id DESC LIMIT 1",
            [(int) $user['id']]
        )->fetch();

        if (!$lecture) {
            $this->db->runQuery(
                "INSERT INTO lectures (id_lecteur, role_lecteur, statut)
                 VALUES (?, 'lecteur', 'en_cours')",
                [(int) $user['id']]
            );

            $lecture = $this->db->runQuery(
                'SELECT id FROM lectures
                 WHERE id_lecteur = ? AND statut IN (?, ?)
                 ORDER BY id DESC LIMIT 1',
                [(int) $user['id'], 'en_cours', 'en_attente']
            )->fetch();
        }

        if (!$lecture) {
            $this->app->halt(500, 'Impossible de créer la lecture.');
            return;
        }

        $emprunteurActif = $this->db->runQuery(
            "SELECT lectures_details.id
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             WHERE lectures_details.id_livre = ?
             AND lectures_details.statut = 'en_cours'
             LIMIT 1",
            [(int) $id]
        )->fetch();

        $statutDetail = $emprunteurActif ? 'en_attente' : 'en_cours';

        $this->db->runQuery(
            "INSERT OR IGNORE INTO lectures_details
             (id_lecture, id_livre, statut)
             VALUES (?, ?, ?)" ,
            [(int) $lecture['id'], (int) $id, $statutDetail]
        );

        $this->db->runQuery(
            "UPDATE lectures
             SET statut = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [$statutDetail, (int) $lecture['id']]
        );

        $message = $statutDetail === 'en_attente'
            ? 'Livre ajouté à votre liste d’attente.'
            : 'Lecture commencée avec succès.';
        $this->definirMessage('success', $message);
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

        $detail = $this->db->runQuery(
            'SELECT lectures_details.id, lectures_details.id_lecture,
                    lectures_details.id_livre, lectures_details.statut
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             WHERE lectures.id_lecteur = ? AND lectures_details.id_livre = ?
             ORDER BY lectures_details.id DESC LIMIT 1',
            [(int) $user['id'], (int) $id]
        )->fetch();

        if (!$detail) {
            $this->app->halt(404, 'Lecture introuvable.');
            return;
        }

        if ($detail['statut'] === 'en_attente') {
            $this->afficherErreur(
                409,
                'Lecture en attente',
                'Ce livre doit être disponible avant que vous puissiez le terminer.'
            );
            return;
        }

        $this->db->runQuery(
            "UPDATE lectures_details
             SET statut = 'termine', updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [(int) $detail['id']]
        );

        $prochain = $this->db->runQuery(
            "SELECT id, id_lecture
             FROM lectures_details
             WHERE id_livre = ? AND statut = 'en_attente'
             ORDER BY id ASC LIMIT 1",
            [(int) $detail['id_livre']]
        )->fetch();

        if ($prochain) {
            $this->db->runQuery(
                "UPDATE lectures_details
                 SET statut = 'en_cours', updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                [(int) $prochain['id']]
            );
            $this->db->runQuery(
                "UPDATE lectures
                 SET statut = 'en_cours', updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?",
                [(int) $prochain['id_lecture']]
            );
        }

        $actives = (int) $this->db->runQuery(
            "SELECT COUNT(*) FROM lectures_details
             WHERE id_lecture = ? AND statut = 'en_cours'",
            [(int) $detail['id_lecture']]
        )->fetchColumn();
        $attentes = (int) $this->db->runQuery(
            "SELECT COUNT(*) FROM lectures_details
             WHERE id_lecture = ? AND statut = 'en_attente'",
            [(int) $detail['id_lecture']]
        )->fetchColumn();

        $statutLecture = $actives > 0 ? 'en_cours' : ($attentes > 0 ? 'en_attente' : 'termine');
        $this->db->runQuery(
            'UPDATE lectures
             SET statut = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ?',
            [$statutLecture, (int) $detail['id_lecture']]
        );

        $this->definirMessage('success', 'Livre marqué comme terminé.');
        $this->app->redirect('/livres/' . (int) $id);
    }

    public function mesLivres(): void
    {
        $user = $this->exigerAuteur();
        if ($user === null) {
            return;
        }

        $livres = $this->db->runQuery(
            'SELECT livres.*
             FROM livres
             WHERE livres.id_auteur = ?
             ORDER BY livres.created_at DESC, livres.id DESC',
            [(int) $user['id']]
        )->fetchAll();

        $this->app->render('livres/mes-livres', [
            'livres' => $livres,
            'utilisateur' => $user
        ]);
    }

    private function enregistrerFichierLivre(): ?string
    {
        $uploadedFiles = $this->app->request()->getUploadedFiles();
        $fichier = $uploadedFiles['fichier_livre'] ?? null;

        if (!$fichier instanceof UploadedFile) {
            return null;
        }

        if ($fichier->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Le fichier PDF n’a pas pu être envoyé.');
        }

        if ($fichier->getSize() > 10 * 1024 * 1024) {
            throw new RuntimeException('Le fichier PDF ne doit pas dépasser 10 Mo.');
        }

        $nomSource = $fichier->getClientFilename();
        $extension = strtolower(pathinfo($nomSource, PATHINFO_EXTENSION));
        if ($extension !== 'pdf') {
            throw new RuntimeException('Seuls les fichiers PDF sont acceptés.');
        }

        $racine = dirname(__DIR__, 2);
        $storageDirectory = $racine . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'livres';
        if (!is_dir($storageDirectory)) {
            if (!mkdir($storageDirectory, 0775, true) && !is_dir($storageDirectory)) {
                throw new RuntimeException('Impossible de créer le dossier de stockage des PDF.');
            }
        }
        @chmod($storageDirectory, 0775);

        if (!is_writable($storageDirectory)) {
            throw new RuntimeException('Le dossier storage/livres n’est pas accessible en écriture.');
        }

        $nomStocke = bin2hex(random_bytes(16)) . '.pdf';
        $cheminRelatif = 'storage/livres/' . $nomStocke;
        $cheminAbsolu = $storageDirectory . DIRECTORY_SEPARATOR . $nomStocke;

        $ancienCwd = getcwd();
        try {
            if ($ancienCwd !== false && realpath($racine) !== false) {
                chdir($racine);
            }
            $fichier->moveTo($cheminRelatif);
        } catch (\Throwable $e) {
            throw new RuntimeException('Impossible d’enregistrer le fichier PDF : ' . $e->getMessage());
        } finally {
            if ($ancienCwd !== false) {
                chdir($ancienCwd);
            }
        }

        if (!is_file($cheminAbsolu)) {
            throw new RuntimeException('Impossible d’enregistrer le fichier PDF.');
        }

        return $cheminRelatif;
    }

    private function supprimerFichierLivre(?string $chemin): void
    {
        if ($chemin === null || $chemin === '') {
            return;
        }

        $racine = dirname(__DIR__, 2);
        $cheminComplet = $racine . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $chemin);

        if (str_starts_with(realpath($cheminComplet) ?: '', realpath($racine . DIRECTORY_SEPARATOR . 'storage') ?: '')
            && is_file($cheminComplet)
        ) {
            unlink($cheminComplet);
        }
    }

    public function telecharger($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT title, fichier_livre FROM livres WHERE id = ?',
            [(int) $id]
        )->fetch();

        if (!$livre || empty($livre['fichier_livre'])) {
            $this->app->halt(404, 'Aucun fichier PDF associé à ce livre.');
            return;
        }

        $racine = dirname(__DIR__, 2);
        $chemin = $racine . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $livre['fichier_livre']);

        if (!is_file($chemin)) {
            $this->app->halt(404, 'Fichier PDF introuvable.');
            return;
        }

        $contenu = file_get_contents($chemin);
        if ($contenu === false) {
            $this->app->halt(500, 'Impossible de lire le fichier PDF.');
            return;
        }

        $nom = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $livre['title']) ?: 'livre';
        $response = $this->app->response();
        $response->header('Content-Type', 'application/pdf');
        $response->header('Content-Disposition', 'inline; filename="' . $nom . '.pdf"');
        $response->write($contenu);
    }

    private function definirMessage(string $type, string $message): void
    {
        $this->session->set('flash', [
            'type' => $type,
            'message' => $message
        ]);
        $this->session->commit();
    }
}