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
            $this->app->halt(403, 'RequÃªte non autorisÃ©e.');
            exit;
        }
    }

    private function normaliserPrix(mixed $value): ?string
    {
        $prix = trim((string) ($value ?? ''));

        if (!preg_match('/^\d+(?:[.,]\d{1,2})?$/', $prix)) {
            return null;
        }

        $prix = str_replace(',', '.', $prix);

        return number_format((float) $prix, 2, '.', '');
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
                'AccÃ¨s interdit',
                'Cette action est rÃ©servÃ©e aux auteurs.'
            );

            return null;
        }

        return $user;
    }

    /**
     * Liste des livres avec recherche, filtres, tri et pagination.
     */
    public function index(): void
    {
        $user = $this->utilisateur();

        // CritÃ¨res de recherche
        $query = trim((string) ($_GET['q'] ?? ''));
        $tri = (string) ($_GET['tri'] ?? 'recent');
        $auteur = (int) ($_GET['auteur'] ?? 0);
        $periode = (string) ($_GET['periode'] ?? '');
        $dateFiltre = trim((string) ($_GET['date'] ?? ''));
        $statutFiltre = trim((string) ($_GET['statut'] ?? ''));

        $categorieId = !empty($_GET['categorie'])
            ? (int) $_GET['categorie']
            : null;

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 5;

        // Tri autorisÃ©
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

        // Recherche par titre ou auteur
        if ($query !== '') {
            $conditions[] = '(livres.title LIKE ? OR utilisateurs.nom LIKE ?)';
            $params[] = '%' . $query . '%';
            $params[] = '%' . $query . '%';
        }

        // Filtre par auteur
        if ($auteur > 0) {
            $conditions[] = 'livres.id_auteur = ?';
            $params[] = $auteur;
        }

        // Filtre par catÃ©gorie
        if ($categorieId !== null) {
            $conditions[] = 'livres.id_categorie = ?';
            $params[] = $categorieId;
        }

        // Filtre par pÃ©riode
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

        // Filtre par annÃ©e
        $driver = strtolower(
            (string) $this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)
        );

        $anneeExpression = $driver === 'mysql'
            ? 'YEAR(livres.created_at)'
            : "strftime('%Y', livres.created_at)";

        if ($dateFiltre !== '' && ctype_digit($dateFiltre)) {
            $conditions[] = $anneeExpression . ' = ?';
            $params[] = $dateFiltre;
        } else {
            $dateFiltre = '';
        }

        // Statut de lecture pour les lecteurs
        $selectStatutLecture = 'NULL AS statut_lecture';
        $selectParams = [];

        if ($user && ($user['role'] ?? '') === 'lecteur') {
            $selectStatutLecture = "(
                SELECT lectures.statut
                FROM lectures
                INNER JOIN lectures_details
                    ON lectures_details.id_lecture = lectures.id
                WHERE lectures.id_lecteur = ?
                  AND lectures_details.id_livre = livres.id
                ORDER BY lectures.updated_at DESC
                LIMIT 1
            ) AS statut_lecture";

            $selectParams[] = (int) $user['id'];

            if ($statutFiltre === 'non_commence') {
                $conditions[] = "NOT EXISTS (
                    SELECT 1
                    FROM lectures
                    INNER JOIN lectures_details
                        ON lectures_details.id_lecture = lectures.id
                    WHERE lectures.id_lecteur = ?
                      AND lectures_details.id_livre = livres.id
                )";

                $params[] = (int) $user['id'];
            } elseif (
                $statutFiltre === 'en_cours' ||
                $statutFiltre === 'termine'
            ) {
                $conditions[] = "EXISTS (
                    SELECT 1
                    FROM lectures
                    INNER JOIN lectures_details
                        ON lectures_details.id_lecture = lectures.id
                    WHERE lectures.id_lecteur = ?
                      AND lectures_details.id_livre = livres.id
                      AND lectures.statut = ?
                )";

                $params[] = (int) $user['id'];
                $params[] = $statutFiltre;
            } else {
                $statutFiltre = '';
            }
        } else {
            $statutFiltre = '';
        }

        $where = count($conditions) > 0
            ? 'WHERE ' . implode(' AND ', $conditions)
            : '';

        // Nombre total de rÃ©sultats
        $total = (int) $this->db->runQuery(
            'SELECT COUNT(*)
             FROM livres
             INNER JOIN utilisateurs
                ON utilisateurs.id = livres.id_auteur
             ' . $where,
            $params
        )->fetchColumn();

        // Pagination
        $totalPages = max(1, (int) ceil($total / $perPage));

        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * $perPage;

        // Liste des livres
        $livres = $this->db->runQuery(
            'SELECT livres.id,
            livres.title,
            livres.content,
            livres.id_auteur,
            livres.id_categorie,
            livres.prix,
            livres.created_at,
            utilisateurs.nom AS nom_auteur,
            categories.nom AS nom_categorie,
            ' . $selectStatutLecture . '
     FROM livres
     INNER JOIN utilisateurs
        ON utilisateurs.id = livres.id_auteur
     LEFT JOIN categories
        ON categories.id = livres.id_categorie
     ' . $where . '
     ORDER BY ' . $tris[$tri] . ', livres.id DESC
     LIMIT ? OFFSET ?',
            array_merge(
                $selectParams,
                $params,
                [$perPage, $offset]
            )
        )->fetchAll();

        // Liste des auteurs
        $auteurs = $this->db->runQuery(
            'SELECT DISTINCT utilisateurs.id, utilisateurs.nom
             FROM utilisateurs
             INNER JOIN livres
                ON livres.id_auteur = utilisateurs.id
             ORDER BY utilisateurs.nom ASC'
        )->fetchAll();

        // Liste des catÃ©gories
        $categories = $this->db->runQuery(
            'SELECT id, nom
             FROM categories
             ORDER BY nom ASC'
        )->fetchAll();

        // AnnÃ©es disponibles
        $annees = $this->db->runQuery(
            'SELECT DISTINCT ' . $anneeExpression . ' AS annee
             FROM livres
             WHERE created_at IS NOT NULL
             ORDER BY annee DESC'
        )->fetchAll();

        $this->app->render('livres/index', [
            'livres' => $livres,
            'recherche' => $query,
            'tri' => $tri,
            'auteur_selectionne' => $auteur,
            'periode' => $periode,
            'categorie_selectionnee' => $categorieId,
            'date_selectionnee' => $dateFiltre,
            'statut_selectionne' => $statutFiltre,
            'auteurs' => $auteurs,
            'categories' => $categories,
            'annees' => $annees,
            'page' => $page,
            'total_pages' => $totalPages,
            'total' => $total,
            'utilisateur' => $user
        ]);
    }

    /**
     * Afficher le dÃ©tail d'un livre.
     */
    public function show($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT livres.*,
                    utilisateurs.nom AS nom_auteur,
                    categories.nom AS nom_categorie
             FROM livres
             INNER JOIN utilisateurs
                ON utilisateurs.id = livres.id_auteur
             LEFT JOIN categories
                ON categories.id = livres.id_categorie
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
                'SELECT lectures.*, lectures_details.id_livre
                 FROM lectures
                 INNER JOIN lectures_details
                    ON lectures_details.id_lecture = lectures.id
                 WHERE lectures.id_lecteur = ?
                   AND lectures_details.id_livre = ?
                 ORDER BY lectures.updated_at DESC
                 LIMIT 1',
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

    /**
     * Afficher le formulaire de crÃ©ation.
     */
    public function createPage(): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

        $categories = $this->db->runQuery(
            'SELECT id, nom FROM categories ORDER BY nom ASC'
        )->fetchAll();

        $this->app->render('livres/form', [
            'livre' => null,
            'action' => '/livres',
            'categories' => $categories
        ]);
    }

    /**
     * Enregistrer un nouveau livre.
     */
    /**
     * Enregistrer un nouveau livre.
     */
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
        $prixSaisi = trim((string) ($data->prix ?? ''));
        $prix = $this->normaliserPrix($prixSaisi);

        $idCategorie = !empty($data->id_categorie)
            ? (int) $data->id_categorie
            : null;

        if ($title === '' || $prix === null) {
            $categories = $this->db->runQuery(
                'SELECT id, nom FROM categories ORDER BY nom ASC'
            )->fetchAll();

            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content,
                    'prix' => $prixSaisi,
                    'id_categorie' => $idCategorie
                ],
                'action' => '/livres',
                'categories' => $categories,
                'erreur' => $title === ''
                    ? 'Le titre est obligatoire.'
                    : 'Veuillez saisir un prix valide.'
            ]);

            return;
        }

        try {
            $fichierLivre = $this->enregistrerFichierLivre();
        } catch (RuntimeException $e) {
            $categories = $this->db->runQuery(
                'SELECT id, nom FROM categories ORDER BY nom ASC'
            )->fetchAll();

            $this->app->render('livres/form', [
                'livre' => [
                    'title' => $title,
                    'content' => $content,
                    'prix' => $prixSaisi,
                    'id_categorie' => $idCategorie
                ],
                'action' => '/livres',
                'categories' => $categories,
                'erreur' => $e->getMessage()
            ]);

            return;
        }

        $this->db->runQuery(
            'INSERT INTO livres
            (
                title,
                id_auteur,
                role_auteur,
                content,
                fichier_livre,
                id_categorie,
                prix
            )
         VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $title,
                (int) $user['id'],
                'auteur',
                $content,
                $fichierLivre,
                $idCategorie,
                $prix
            ]
        );

        $this->definirMessage(
            'success',
            'Le livre a Ã©tÃ© crÃ©Ã© avec succÃ¨s.'
        );

        $this->app->redirect('/livres');
    }

    /**
     * Afficher le formulaire de modification.
     */
    public function editPage($id): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

        $livre = $this->db->runQuery(
            'SELECT *
             FROM livres
             WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livre) {
            $this->app->halt(
                404,
                'Livre introuvable ou accÃ¨s refusÃ©.'
            );
            return;
        }

        $categories = $this->db->runQuery(
            'SELECT id, nom FROM categories ORDER BY nom ASC'
        )->fetchAll();

        $this->app->render('livres/form', [
            'livre' => $livre,
            'action' => '/livres/' . (int) $id . '/modifier',
            'categories' => $categories
        ]);
    }

    /**
     * Modifier un livre.
     */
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
        $prixSaisi = trim((string) ($data->prix ?? ''));
        $prix = $this->normaliserPrix($prixSaisi);

        $idCategorie = !empty($data->id_categorie)
            ? (int) $data->id_categorie
            : null;

        $livreActuel = $this->db->runQuery(
            'SELECT fichier_livre, prix
         FROM livres
         WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livreActuel) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        if ($title === '' || $prix === null) {
            $categories = $this->db->runQuery(
                'SELECT id, nom FROM categories ORDER BY nom ASC'
            )->fetchAll();

            $this->app->render('livres/form', [
                'livre' => [
                    'id' => (int) $id,
                    'title' => $title,
                    'content' => $content,
                    'prix' => $prixSaisi,
                    'id_categorie' => $idCategorie,
                    'fichier_livre' => $livreActuel['fichier_livre']
                ],
                'action' => '/livres/' . (int) $id . '/modifier',
                'categories' => $categories,
                'erreur' => $title === ''
                    ? 'Le titre est obligatoire.'
                    : 'Veuillez saisir un prix valide.'
            ]);

            return;
        }

        try {
            $nouveauFichier = $this->enregistrerFichierLivre();
        } catch (RuntimeException $e) {
            $categories = $this->db->runQuery(
                'SELECT id, nom FROM categories ORDER BY nom ASC'
            )->fetchAll();

            $this->app->render('livres/form', [
                'livre' => [
                    'id' => (int) $id,
                    'title' => $title,
                    'content' => $content,
                    'prix' => $prixSaisi,
                    'id_categorie' => $idCategorie,
                    'fichier_livre' => $livreActuel['fichier_livre']
                ],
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
         SET title = ?,
             content = ?,
             prix = ?,
             updated_at = CURRENT_TIMESTAMP,
             fichier_livre = ?,
             id_categorie = ?
         WHERE id = ? AND id_auteur = ?',
            [
                $title,
                $content,
                $prix,
                $fichierLivre,
                $idCategorie,
                (int) $id,
                (int) $user['id']
            ]
        );

        if ($nouveauFichier !== null && $ancienFichier !== null) {
            $this->supprimerFichierLivre($ancienFichier);
        }

        $this->definirMessage(
            'success',
            'Le livre a Ã©tÃ© modifiÃ© avec succÃ¨s.'
        );

        $this->app->redirect('/livres/' . (int) $id);
    }

    /**
     * Supprimer un livre.
     */
    public function delete($id): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

        $this->verifierCsrf();

        $data = $this->app->request()->data;

        if (($data->confirmation ?? '') !== 'oui') {
            $this->app->halt(
                400,
                'Veuillez confirmer la suppression.'
            );
            return;
        }

        $livre = $this->db->runQuery(
            'SELECT fichier_livre
             FROM livres
             WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        )->fetch();

        if (!$livre) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        $stmt = $this->db->runQuery(
            'DELETE FROM livres
             WHERE id = ? AND id_auteur = ?',
            [(int) $id, (int) $user['id']]
        );

        if ($stmt->rowCount() === 0) {
            $this->app->halt(404, 'Livre introuvable.');
            return;
        }

        $this->supprimerFichierLivre(
            !empty($livre['fichier_livre'])
                ? (string) $livre['fichier_livre']
                : null
        );

        $this->definirMessage(
            'success',
            'Le livre a Ã©tÃ© supprimÃ© avec succÃ¨s.'
        );

        $this->app->redirect('/mes-livres');
    }

    /**
     * Commencer la lecture d'un livre.
     */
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
                'Accâ”œÂ¿s interdit',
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

        // Rechercher une session de lecture en cours
        $lecture = $this->db->runQuery(
            "SELECT id
             FROM lectures
             WHERE id_lecteur = ?
               AND statut = 'en_cours'
             ORDER BY created_at DESC
             LIMIT 1",
            [(int) $user['id']]
        )->fetch();

        // Crâ”œÂ®er une session si aucune n'existe
        if (!$lecture) {
            $this->db->runQuery(
                "INSERT INTO lectures
                    (id_lecteur, role_lecteur, statut)
                 VALUES (?, 'lecteur', 'en_cours')",
                [(int) $user['id']]
            );

            $lecture = $this->db->runQuery(
                "SELECT id
                 FROM lectures
                 WHERE id_lecteur = ?
                   AND statut = 'en_cours'
                 ORDER BY id DESC
                 LIMIT 1",
                [(int) $user['id']]
            )->fetch();
        }

        if (!$lecture) {
            $this->app->halt(
                500,
                'Impossible de crâ”œÂ®er la lecture.'
            );
            return;
        }

        // Ajouter le livre â”œÃ¡ la session
        $this->db->runQuery(
            'INSERT OR IGNORE INTO lectures_details
                (id_lecture, id_livre)
             VALUES (?, ?)',
            [(int) $lecture['id'], (int) $id]
        );

        $this->definirMessage(
            'success',
            'Lecture commencâ”œÂ®e avec succâ”œÂ¿s.'
        );

        $this->app->redirect('/livres/' . (int) $id);
    }

    /**
     * Terminer la lecture d'un livre.
     */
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
                'Accâ”œÂ¿s interdit',
                'Seuls les lecteurs peuvent terminer une lecture.'
            );
            return;
        }

        $this->verifierCsrf();

        // Retrouver la session contenant ce livre
        $lecture = $this->db->runQuery(
            "SELECT lectures.id
             FROM lectures
             INNER JOIN lectures_details
                ON lectures_details.id_lecture = lectures.id
             WHERE lectures.id_lecteur = ?
               AND lectures_details.id_livre = ?
               AND lectures.statut = 'en_cours'
             ORDER BY lectures.updated_at DESC
             LIMIT 1",
            [(int) $user['id'], (int) $id]
        )->fetch();

        if (!$lecture) {
            $this->app->halt(404, 'Lecture introuvable.');
            return;
        }

        // Terminer la session de lecture
        $this->db->runQuery(
            "UPDATE lectures
             SET statut = 'termine',
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [(int) $lecture['id']]
        );

        $this->definirMessage(
            'success',
            'Lecture terminâ”œÂ®e avec succâ”œÂ¿s.'
        );

        $this->app->redirect('/livres/' . (int) $id);
    }

    /**
     * Liste des livres appartenant â”œÃ¡ l'auteur connectâ”œÂ®.
     */
    public function mesLivres(): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

        // Critâ”œÂ¿res de recherche et de filtrage
        $recherche = trim((string) ($_GET['q'] ?? ''));
        $tri = (string) ($_GET['tri'] ?? 'recent');
        $pdf = (string) ($_GET['pdf'] ?? '');

        // Tri autorisâ”œÂ®
        $tris = [
            'recent' => 'livres.created_at DESC',
            'ancien' => 'livres.created_at ASC',
            'titre_asc' => 'livres.title COLLATE NOCASE ASC',
            'titre_desc' => 'livres.title COLLATE NOCASE DESC'
        ];

        if (!isset($tris[$tri])) {
            $tri = 'recent';
        }

        // Conditions SQL
        $conditions = ['livres.id_auteur = ?'];
        $params = [(int) $user['id']];

        if ($recherche !== '') {
            $conditions[] = 'livres.title LIKE ?';
            $params[] = '%' . $recherche . '%';
        }

        if ($pdf === 'avec') {
            $conditions[] = "livres.fichier_livre IS NOT NULL
                             AND livres.fichier_livre != ''";
        } elseif ($pdf === 'sans') {
            $conditions[] = "(livres.fichier_livre IS NULL
                              OR livres.fichier_livre = '')";
        } else {
            $pdf = '';
        }

        $where = 'WHERE ' . implode(' AND ', $conditions);

        // Râ”œÂ®cupâ”œÂ®ration des livres avec leur catâ”œÂ®gorie
        $livres = $this->db->runQuery(
            'SELECT livres.id,
            livres.title,
            livres.content,
            livres.fichier_livre,
            livres.id_categorie,
            livres.prix,
            livres.created_at,
            livres.updated_at,
            categories.nom AS nom_categorie
     FROM livres
     LEFT JOIN categories
        ON categories.id = livres.id_categorie
     ' . $where . '
     ORDER BY ' . $tris[$tri] . ', livres.id DESC',
            $params
        )->fetchAll();
    }

    /**
     * Tâ”œÂ®lâ”œÂ®charger le fichier PDF d'un livre.
     */
    public function telecharger($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT title, fichier_livre
             FROM livres
             WHERE id = ?',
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

        $filename = preg_replace(
            '/[^a-zA-Z0-9._-]+/',
            '-',
            (string) $livre['title']
        );

        $filename = trim((string) $filename, '-');

        if ($filename === '') {
            $filename = 'livre';
        }

        $this->app->response()->downloadFile(
            $fullPath,
            $filename . '.pdf'
        );
    }

    /**
     * Dâ”œÂ®finir un message flash.
     */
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

    /**
     * Afficher une page d'erreur.
     */
    private function afficherErreur(
        int $code,
        string $titre,
        string $message
    ): void {
        $this->app->response()->status($code);

        $this->app->render('errors/error', [
            'code' => $code,
            'titre' => $titre,
            'message' => $message
        ]);
    }

    /**
     * Enregistrer un fichier PDF.
     */
    private function enregistrerFichierLivre(): ?string
    {
        $files = $this->app->request()->getUploadedFiles();

        if (!isset($files['fichier_livre'])) {
            return null;
        }

        $file = $files['fichier_livre'];

        if (!($file instanceof UploadedFile)) {
            throw new RuntimeException(
                'Veuillez sâ”œÂ®lectionner un seul fichier PDF.'
            );
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException(
                'Le tâ”œÂ®lâ”œÂ®versement du fichier a â”œÂ®chouâ”œÂ®.'
            );
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            throw new RuntimeException(
                'Le fichier PDF ne doit pas dâ”œÂ®passer 10 Mo.'
            );
        }

        $extension = strtolower(
            pathinfo(
                $file->getClientFilename(),
                PATHINFO_EXTENSION
            )
        );

        $mime = mime_content_type($file->getTempName());

        if ($extension !== 'pdf' || $mime !== 'application/pdf') {
            throw new RuntimeException(
                'Le fichier doit â”œÂ¬tre au format PDF.'
            );
        }

        $projectRoot = dirname(__DIR__, 2);

        $directory = $projectRoot . DIRECTORY_SEPARATOR
            . 'storage' . DIRECTORY_SEPARATOR . 'livres';

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0775, true)
        ) {
            throw new RuntimeException(
                'Impossible de crâ”œÂ®er le dossier de stockage.'
            );
        }

        $relativePath = 'storage/livres/'
            . bin2hex(random_bytes(16)) . '.pdf';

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

            throw new RuntimeException(
                'Impossible dÃ”Ã‡Ã–enregistrer le fichier PDF.'
            );
        }

        if ($oldWorkingDirectory !== false) {
            chdir($oldWorkingDirectory);
        }

        return $relativePath;
    }

    /**
     * Supprimer le fichier PDF d'un livre.
     */
    private function supprimerFichierLivre(
        ?string $relativePath
    ): void {
        if (
            !$relativePath ||
            strncmp($relativePath, 'storage/livres/', 15) !== 0
        ) {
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
