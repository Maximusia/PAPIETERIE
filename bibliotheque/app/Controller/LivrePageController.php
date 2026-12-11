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
    

    
public function index(): void
{
    // Récupération des critères
    $query = trim((string) ($_GET['q'] ?? ''));
    $tri = (string) ($_GET['tri'] ?? 'recent');
    $auteur = (int) ($_GET['auteur'] ?? 0);
    $periode = (string) ($_GET['periode'] ?? '');

    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = 5;
    $offset = ($page - 1) * $perPage;

    // Tri autorisé
    $tris = [
        'recent' => 'livres.created_at DESC',
        'ancien' => 'livres.created_at ASC',
        'titre_asc' => 'livres.title ASC',
        'titre_desc' => 'livres.title DESC',
        'auteur_asc' => 'utilisateurs.nom ASC'
    ];

    if (!isset($tris[$tri])) {
        $tri = 'recent';
    }

    // Construction des conditions SQL
    $conditions = [];
    $params = [];

    if ($query !== '') {
        $conditions[] = '(livres.title LIKE ? OR utilisateurs.nom LIKE ?)';
        $params[] = '%' . $query . '%';
        $params[] = '%' . $query . '%';
    }

    if ($auteur > 0) {
        $conditions[] = 'livres.id_auteur = ?';
        $params[] = $auteur;
    }

    // Filtre par période
    $periodes = [
        '7j' => '-7 days',
        '30j' => '-30 days',
        '365j' => '-365 days'
    ];

    if (isset($periodes[$periode])) {
        $conditions[] = "date(livres.created_at) >= date('now', ?)";
        $params[] = $periodes[$periode];
    } else {
        $periode = '';
    }

    $where = count($conditions) > 0
        ? 'WHERE ' . implode(' AND ', $conditions)
        : '';

    // Nombre total de résultats
    $total = (int) $this->db->runQuery(
        'SELECT COUNT(*)
         FROM livres
         INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
         ' . $where,
        $params
    )->fetchColumn();

    // Liste des livres
    $livres = $this->db->runQuery(
        'SELECT livres.id, livres.title, livres.content,
                livres.id_auteur, livres.created_at,
                utilisateurs.nom AS nom_auteur
         FROM livres
         INNER JOIN utilisateurs ON utilisateurs.id = livres.id_auteur
         ' . $where . '
         ORDER BY ' . $tris[$tri] . ', livres.id DESC
         LIMIT ? OFFSET ?',
        array_merge($params, [$perPage, $offset])
    )->fetchAll();

    // Liste des auteurs pour le filtre
    $auteurs = $this->db->runQuery(
        'SELECT DISTINCT utilisateurs.id, utilisateurs.nom
         FROM utilisateurs
         INNER JOIN livres ON livres.id_auteur = utilisateurs.id
         ORDER BY utilisateurs.nom ASC'
    )->fetchAll();

    $totalPages = max(1, (int) ceil($total / $perPage));

    // Éviter une page vide si les filtres changent
    if ($page > $totalPages) {
        $page = $totalPages;
    }

    $this->app->render('livres/index', [
        'livres' => $livres,
        'recherche' => $query,
        'tri' => $tri,
        'auteur_selectionne' => $auteur,
        'periode' => $periode,
        'auteurs' => $auteurs,
        'page' => $page,
        'total_pages' => $totalPages,
        'total' => $total,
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

        try {
            $fichierLivre = $this->enregistrerFichierLivre();
        } catch (RuntimeException $e) {
            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content
                ],
                'action' => '/livres',
                'erreur' => $e->getMessage()
            ]);
            return;
        }

        $this->db->runQuery(
            'INSERT INTO livres (title, id_auteur, role_auteur, content, fichier_livre)
             VALUES (?, ?, ?, ?, ?)',
            [$title, (int) $user['id'], 'auteur', $content, $fichierLivre]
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
            $livreActuel['title'] = $title;
            $livreActuel['content'] = $content;
            $livreActuel['id'] = (int) $id;

            $this->app->render('livres/form', [
                'livre' => $livreActuel,
                'action' => '/livres/' . (int) $id . '/modifier',
                'erreur' => $e->getMessage()
            ]);
            return;
        }

        $ancienFichier = !empty($livreActuel['fichier_livre'])
            ? (string) $livreActuel['fichier_livre']
            : null;
        $fichierLivre = $nouveauFichier ?? $ancienFichier;

        $stmt = $this->db->runQuery(
            'UPDATE livres
             SET title = ?, content = ?, updated_at = CURRENT_TIMESTAMP, fichier_livre = ?
             WHERE id = ? AND id_auteur = ?',
            [$title, $content, $fichierLivre, (int) $id, (int) $user['id']]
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

    
public function mesLivres(): void
{
    $user = $this->exigerAuteur();

    if ($user === null) {
        return;
    }

    // Critères de recherche et de filtrage
    $recherche = trim((string) ($_GET['q'] ?? ''));
    $tri = (string) ($_GET['tri'] ?? 'recent');
    $pdf = (string) ($_GET['pdf'] ?? '');

    // Tri autorisé
    $tris = [
        'recent' => 'created_at DESC',
        'ancien' => 'created_at ASC',
        'titre_asc' => 'title COLLATE NOCASE ASC',
        'titre_desc' => 'title COLLATE NOCASE DESC'
    ];

    if (!isset($tris[$tri])) {
        $tri = 'recent';
    }

    // Conditions SQL
    $conditions = ['id_auteur = ?'];
    $params = [(int) $user['id']];

    if ($recherche !== '') {
        $conditions[] = 'title LIKE ?';
        $params[] = '%' . $recherche . '%';
    }

    if ($pdf === 'avec') {
        $conditions[] = "fichier_livre IS NOT NULL AND fichier_livre != ''";
    } elseif ($pdf === 'sans') {
        $conditions[] = "(fichier_livre IS NULL OR fichier_livre = '')";
    } else {
        $pdf = '';
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    // Récupération des livres
    $livres = $this->db->runQuery(
        'SELECT id, title, content, fichier_livre, created_at, updated_at
         FROM livres
         ' . $where . '
         ORDER BY ' . $tris[$tri] . ', id DESC',
        $params
    )->fetchAll();

    $this->app->render('livres/mes-livres', [
        'livres' => $livres,
        'utilisateur' => $user,
        'recherche' => $recherche,
        'tri' => $tri,
        'pdf' => $pdf
    ]);
}

    public function telecharger($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT title, fichier_livre FROM livres WHERE id = ?',
            [(int) $id]
        )->fetch();

        if (!$livre || empty($livre['fichier_livre'])) {
            $this->app->halt(404, 'Fichier introuvable.');
            return;
        }

        $relativePath = (string) $livre['fichier_livre'];
        if (strncmp($relativePath, 'storage/livres/', 15) !== 0) {
            $this->app->halt(404, 'Fichier introuvable.');
            return;
        }

        $projectRoot = dirname(__DIR__, 2);
        $fullPath = $projectRoot . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if (!is_file($fullPath)) {
            $this->app->halt(404, 'Fichier introuvable.');
            return;
        }

        $filename = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string) $livre['title']);
        $filename = trim((string) $filename, '-');
        if ($filename === '') {
            $filename = 'livre';
        }

        $this->app->response()->downloadFile($fullPath, $filename . '.pdf');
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

    private function enregistrerFichierLivre(): ?string
    {
        $files = $this->app->request()->getUploadedFiles();
        if (!isset($files['fichier_livre'])) {
            return null;
        }

        $file = $files['fichier_livre'];
        if (!($file instanceof UploadedFile)) {
            throw new RuntimeException('Veuillez sélectionner un seul fichier PDF.');
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Le téléversement du fichier a échoué.');
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            throw new RuntimeException('Le fichier PDF ne doit pas dépasser 10 Mo.');
        }

        $extension = strtolower(pathinfo($file->getClientFilename(), PATHINFO_EXTENSION));
        $mime = mime_content_type($file->getTempName());
        if ($extension !== 'pdf' || $mime !== 'application/pdf') {
            throw new RuntimeException('Le fichier doit être au format PDF.');
        }

        $projectRoot = dirname(__DIR__, 2);
        $directory = $projectRoot . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'livres';

        if (!is_dir($directory) && !mkdir($directory, 0775, true)) {
            throw new RuntimeException('Impossible de créer le dossier de stockage.');
        }

        $relativePath = 'storage/livres/' . bin2hex(random_bytes(16)) . '.pdf';
        $oldWorkingDirectory = getcwd();

        if ($oldWorkingDirectory !== false) {
            chdir($projectRoot);
        }

        try {
            $file->moveTo($relativePath);
        } catch (\Throwable $e) {
            if ($oldWorkingDirectory !== false) {
                chdir($oldWorkingDirectory);
            }
            throw new RuntimeException('Impossible d’enregistrer le fichier PDF.');
        }

        if ($oldWorkingDirectory !== false) {
            chdir($oldWorkingDirectory);
        }

        return $relativePath;
    }

    private function supprimerFichierLivre(?string $relativePath): void
    {
        if (!$relativePath || strncmp($relativePath, 'storage/livres/', 15) !== 0) {
            return;
        }

        $projectRoot = dirname(__DIR__, 2);
        $fullPath = $projectRoot . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        if (is_file($fullPath)) {
            unlink($fullPath);
        }
    }
}
