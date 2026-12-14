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
            $this->app->halt(403, 'Requête non autorisée.');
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
                'Accès interdit',
                'Cette action est réservée aux auteurs.'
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

        // Critères de recherche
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

        // Filtre par catégorie
        if ($categorieId !== null) {
            $conditions[] = 'livres.id_categorie = ?';
            $params[] = $categorieId;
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

        // Filtre par année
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
            }
        } else {
            $statutFiltre = '';
        }

        $where = count($conditions) > 0
            ? 'WHERE ' . implode(' AND ', $conditions)
            : '';

        // Nombre total de résultats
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

        // Liste des catégories
        $categories = $this->db->runQuery(
            'SELECT id, nom
             FROM categories
             ORDER BY nom ASC'
        )->fetchAll();

        // Années disponibles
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
     * Afficher le détail d'un livre.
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
     * Afficher le formulaire de création.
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
            'Le livre a été créé avec succès.'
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
                'Livre introuvable ou accès refusé.'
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
            'Le livre a été modifié avec succès.'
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
            'Le livre a été supprimé avec succès.'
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

        // Rechercher une session de lecture en cours
        $lecture = $this->db->runQuery(
$lecture = $this->db->runQuery(
    "SELECT id
     FROM lectures
     WHERE id_lecteur = ?
       AND statut = 'en_cours'
     ORDER BY created_at DESC
     LIMIT 1",
    [(int) $user['id']]
)->fetch();
            [(int) $user['id']]
        )->fetch();

        // Créer une session si aucune n'existe
        if (!$lecture) {
            $this->db->runQuery(
                "INSERT INTO lectures
                    (id_lecteur, role_lecteur, statut)
                 VALUES (?, 'lecteur', 'en_cours')",
                [(int) $user['id']]
            );

            $lecture = $this->db->runQuery(
$lecture = $this->db->runQuery(
    "SELECT id
     FROM lectures
     WHERE id_lecteur = ?
       AND statut = 'en_cours'
     ORDER BY id DESC
     LIMIT 1",
    [(int) $user['id']]
)->fetch();
            )->fetch();
        }

        if (!$lecture) {
            $this->app->halt(
                500,
                'Impossible de créer la lecture.'
            );
            return;
        }

<<<<<<< HEAD
        // Ajouter le livre à la session
$this->db->runQuery(
    'INSERT OR IGNORE INTO lectures_details
        (id_lecture, id_livre)
     VALUES (?, ?)',
    [(int) $lecture['id'], (int) $id]
);

$this->definirMessage(
    'success',
    'Lecture commencée avec succès.'
);

=======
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
>>>>>>> origin/Yrielle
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
                'Accès interdit',
                'Seuls les lecteurs peuvent terminer une lecture.'
            );
            return;
        }

        $this->verifierCsrf();

<<<<<<< HEAD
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
=======
        $detail = $this->db->runQuery(
            'SELECT lectures_details.id, lectures_details.id_lecture,
                    lectures_details.id_livre, lectures_details.statut
             FROM lectures_details
             INNER JOIN lectures ON lectures.id = lectures_details.id_lecture
             WHERE lectures.id_lecteur = ? AND lectures_details.id_livre = ?
             ORDER BY lectures_details.id DESC LIMIT 1',
>>>>>>> origin/Yrielle
            [(int) $user['id'], (int) $id]
        )->fetch();

        if (!$lecture) {
            $this->app->halt(404, 'Lecture introuvable.');
            return;
        }

<<<<<<< HEAD
        // Terminer la session de lecture
=======
        if ($detail['statut'] === 'en_attente') {
            $this->afficherErreur(
                409,
                'Lecture en attente',
                'Ce livre doit être disponible avant que vous puissiez le terminer.'
            );
            return;
        }

>>>>>>> origin/Yrielle
        $this->db->runQuery(
            "UPDATE lectures
             SET statut = 'termine',
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = ?",
            [(int) $lecture['id']]
        );

<<<<<<< HEAD
        $this->definirMessage(
            'success',
            'Lecture terminée avec succès.'
        );

=======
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
>>>>>>> origin/Yrielle
        $this->app->redirect('/livres/' . (int) $id);
    }

    /**
     * Liste des livres appartenant à l'auteur connecté.
     */
    public function mesLivres(): void
    {
        $user = $this->exigerAuteur();

        if ($user === null) {
            return;
        }

<<<<<<< HEAD
        // Critères de recherche et de filtrage
        $recherche = trim((string) ($_GET['q'] ?? ''));
        $tri = (string) ($_GET['tri'] ?? 'recent');
        $pdf = (string) ($_GET['pdf'] ?? '');
=======
        $livres = $this->db->runQuery(
            'SELECT livres.*
             FROM livres
             WHERE livres.id_auteur = ?
             ORDER BY livres.created_at DESC, livres.id DESC',
            [(int) $user['id']]
        )->fetchAll();
>>>>>>> origin/Yrielle

        // Tri autorisé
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

        // Récupération des livres avec leur catégorie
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

<<<<<<< HEAD
    /**
     * Télécharger le fichier PDF d'un livre.
     */
=======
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

>>>>>>> origin/Yrielle
    public function telecharger($id): void
    {
        $livre = $this->db->runQuery(
            'SELECT title, fichier_livre
             FROM livres
             WHERE id = ?',
            [(int) $id]
        )->fetch();

        if (!$livre || empty($livre['fichier_livre'])) {
            $this->app->halt(404, 'Aucun fichier PDF associé à ce livre.');
            return;
        }

<<<<<<< HEAD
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
=======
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
>>>>>>> origin/Yrielle
    }

    /**
     * Définir un message flash.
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
<<<<<<< HEAD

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
                'Veuillez sélectionner un seul fichier PDF.'
            );
        }

        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException(
                'Le téléversement du fichier a échoué.'
            );
        }

        if ($file->getSize() > 10 * 1024 * 1024) {
            throw new RuntimeException(
                'Le fichier PDF ne doit pas dépasser 10 Mo.'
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
                'Le fichier doit être au format PDF.'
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
                'Impossible de créer le dossier de stockage.'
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
                'Impossible d’enregistrer le fichier PDF.'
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
=======
}
>>>>>>> origin/Yrielle
