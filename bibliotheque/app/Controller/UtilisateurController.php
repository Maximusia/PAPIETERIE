<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Utilisateur;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class UtilisateurController
{
    private $app;
    private $db;
    private Session $session;

    public function __construct(Engine $app, SimplePdo $db, Session $session)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }
    public function registerPage(): void
    {
        $csrfToken = bin2hex(random_bytes(32));

        $this->session->set('csrf_token', $csrfToken);

        $this->app->render('auth/register', [
            'csrf_token' => $csrfToken
        ]);
    }
    public function registerSubmit(): void
    {
        $data = $this->app->request()->data;

        // Vérification CSRF
        $csrfToken = (string) ($data->csrf_token ?? '');
        $sessionToken = $this->session->get('csrf_token');

        if (
            !is_string($sessionToken) ||
            $sessionToken === '' ||
            !hash_equals($sessionToken, $csrfToken)
        ) {
            $this->app->halt(403, 'Requête non autorisée.');
            return;
        }

        $nom = trim((string) ($data->nom ?? ''));
        $email = trim((string) ($data->email ?? ''));
        $motDePasse = (string) ($data->mot_de_passe ?? '');
        $roleDemande = (string) ($data->role ?? 'lecteur');

        // Validation
        if (
            $nom === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($motDePasse) < 8 ||
            !in_array($roleDemande, ['lecteur', 'auteur'], true)
        ) {
            $this->app->halt(400, 'Informations invalides.');
            return;
        }

        // Vérifier si l'adresse existe déjà
        $stmt = $this->db->runQuery(
            'SELECT id FROM utilisateurs WHERE email = ?',
            [$email]
        );

        if ($stmt->fetch()) {
            $this->app->halt(409, 'Cette adresse email est déjà utilisée.');
            return;
        }

        // Tous les comptes commencent comme lecteurs.
        // Le choix auteur déclenche uniquement une demande en attente.
        $role = 'lecteur';
        $hash = password_hash($motDePasse, PASSWORD_DEFAULT);

        $this->db->beginTransaction();

        try {
            $this->db->runQuery(
                'INSERT INTO utilisateurs (nom, email, role, mot_de_passe)
                 VALUES (?, ?, ?, ?)',
                [$nom, $email, $role, $hash]
            );

            $id = (int) $this->db->lastInsertId();

            if ($roleDemande === 'auteur') {
                $this->db->runQuery(
                    "INSERT INTO demandes_auteur (id_utilisateur)
                     VALUES (?)",
                    [$id]
                );
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            $this->app->halt(500, 'Impossible de créer le compte.');
            return;
        }

        // Connexion automatique
        $this->session->regenerate(true);

        $this->session->set('utilisateur', [
            'id' => $id,
            'nom' => $nom,
            'email' => $email,
            'role' => $role,
            'demande_auteur' => $roleDemande === 'auteur'
        ]);

        $this->session->set('nouvel_inscrit', true);

        $this->session->delete('csrf_token');
        $this->session->commit();

        $this->app->redirect('/');
    }
    public function loginPage(): void
    {
        $csrfToken = bin2hex(random_bytes(32));

        $this->session->set('csrf_token', $csrfToken);

        $this->app->render('auth/login', [
            'csrf_token' => $csrfToken
        ]);
    }
    public function loginSubmit(): void
    {
        $data = $this->app->request()->data;

        // Vérification CSRF
        $csrfToken = (string) ($data->csrf_token ?? '');
        $sessionToken = $this->session->get('csrf_token');

        if (
            !is_string($sessionToken) ||
            $sessionToken === '' ||
            !hash_equals($sessionToken, $csrfToken)
        ) {
            $this->app->halt(403, 'Requête non autorisée.');
            return;
        }

        $email = trim((string) ($data->email ?? ''));
        $motDePasse = (string) ($data->mot_de_passe ?? '');

        if ($email === '' || $motDePasse === '') {
            $this->app->halt(400, 'Email et mot de passe obligatoires.');
            return;
        }

        // Rechercher l'utilisateur
        $stmt = $this->db->runQuery(
            'SELECT id, nom, email, role, mot_de_passe
            FROM utilisateurs
            WHERE email = ?',
            [$email]
        );

        $utilisateur = $stmt->fetch();

        // Vérifier les identifiants
        if (
            !$utilisateur ||
            empty($utilisateur['mot_de_passe']) ||
            !password_verify($motDePasse, $utilisateur['mot_de_passe'])
        ) {
            $this->app->render('auth/login', [
                'csrf_token' => $sessionToken,
                'erreur' => 'Adresse e-mail ou mot de passe incorrect.'
            ]);
            return;
        }

        // Renouveler la session
        $this->session->regenerate(true);

        $this->session->set('utilisateur', [
            'id' => (int) $utilisateur['id'],
            'nom' => $utilisateur['nom'],
            'email' => $utilisateur['email'],
            'role' => $utilisateur['role']
        ]);

        $this->session->delete('nouvel_inscrit');
        $this->session->commit();

        $this->app->redirect('/');
    }

    public function logoutSubmit(): void
    {
        $data = $this->app->request()->data;

        $csrfToken = (string) ($data->csrf_token ?? '');
        $sessionToken = $this->session->get('csrf_token');

        if (
            !is_string($sessionToken) ||
            $sessionToken === '' ||
            !hash_equals($sessionToken, $csrfToken)
        ) {
            $this->app->halt(403, 'Requête non autorisée.');
            return;
        }

        $this->session->delete('nouvel_inscrit');
        $this->session->clear();
        $this->session->regenerate(true);
        $this->session->commit();

        $this->app->redirect('/');
    }

    public function apiIndex(): void
    {
        $utilisateur = new Utilisateur($this->db);

        $utilisateurs = $utilisateur
            ->orderByColumn('id', 'ASC')
            ->findAll();

        $data = [];

        foreach ($utilisateurs as $row) {
            if (!$row instanceof Utilisateur) {
                continue;
            }

            $data[] = [
                'id' => $row->id,
                'nom' => $row->nom,
                'email' => $row->email,
                'role' => $row->role,
            ];
        }

        $this->app->json($data, 200, true, 'utf-8', JSON_PRETTY_PRINT);
    }
    public function store(): void
    {
        $data = $this->app->request()->data;

        $nom = trim((string) ($data->nom ?? ''));
        $email = trim((string) ($data->email ?? ''));
        $motDePasse = (string) ($data->mot_de_passe ?? '');
        $roleDemande = (string) ($data->role ?? 'lecteur');

        if (
            $nom === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            strlen($motDePasse) < 8 ||
            !in_array($roleDemande, ['lecteur', 'auteur'], true)
        ) {
            $this->app->json([
                'erreur' => 'Informations invalides.'
            ], 400);
            return;
        }

        $stmt = $this->db->runQuery(
            'SELECT id FROM utilisateurs WHERE email = ?',
            [$email]
        );

        if ($stmt->fetch()) {
            $this->app->json([
                'erreur' => 'Cette adresse email est déjà utilisée.'
            ], 409);
            return;
        }

        // Toute inscription publique crée un compte lecteur.
        // Le choix auteur crée une demande en attente.
        $role = 'lecteur';
        $hash = password_hash($motDePasse, PASSWORD_DEFAULT);

        $this->db->beginTransaction();

        try {
            $this->db->runQuery(
                'INSERT INTO utilisateurs (nom, email, role, mot_de_passe)
             VALUES (?, ?, ?, ?)',
                [$nom, $email, $role, $hash]
            );

            $id = (int) $this->db->lastInsertId();

            if ($roleDemande === 'auteur') {
                $this->db->runQuery(
                    "INSERT INTO demandes_auteur (id_utilisateur)
                 VALUES (?)",
                    [$id]
                );
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            $this->app->json([
                'erreur' => 'Impossible de créer le compte.'
            ], 500);
            return;
        }

        $this->app->json([
            'message' => 'Inscription réussie.',
            'id' => $id,
            'nom' => $nom,
            'email' => $email,
            'role' => $role
        ], 201);
    }
    public function login(): void
    {
        $data = $this->app->request()->data;

        $email = trim((string) ($data->email ?? ''));
        $motDePasse = (string) ($data->mot_de_passe ?? '');

        // Vérifier les champs
        if ($email === '' || $motDePasse === '') {
            $this->app->json([
                'erreur' => 'Email et mot de passe obligatoires.'
            ], 400);
            return;
        }

        // Rechercher l'utilisateur
        $stmt = $this->db->runQuery(
            'SELECT id, nom, email, role, mot_de_passe
         FROM utilisateurs
         WHERE email = ?',
            [$email]
        );

        $utilisateur = $stmt->fetch();

        // Vérifier les identifiants
        if (
            !$utilisateur ||
            empty($utilisateur['mot_de_passe']) ||
            !password_verify($motDePasse, $utilisateur['mot_de_passe'])
        ) {
            $this->app->json([
                'erreur' => 'Email ou mot de passe incorrect.'
            ], 401);
            return;
        }

        // Renouveler l'identifiant de session
        $this->session->regenerate(true);

        // Enregistrer l'utilisateur connecté
        $this->session->set('utilisateur', [
            'id' => (int) $utilisateur['id'],
            'nom' => $utilisateur['nom'],
            'email' => $utilisateur['email'],
            'role' => $utilisateur['role']
        ]);

        $this->session->commit();

        $this->app->json([
            'message' => 'Connexion réussie.',
            'utilisateur' => [
                'id' => (int) $utilisateur['id'],
                'nom' => $utilisateur['nom'],
                'email' => $utilisateur['email'],
                'role' => $utilisateur['role']
            ]
        ], 200);
    }
    public function me(): void
    {
        $utilisateur = $this->session->get('utilisateur');

        if (!$utilisateur) {
            $this->app->json([
                'erreur' => 'Vous devez être connecté.'
            ], 401);
            return;
        }

        $this->app->json([
            'utilisateur' => $utilisateur
        ], 200);
    }
    public function logout(): void
    {
        $this->session->delete('nouvel_inscrit');
        $this->session->clear();
        $this->session->commit();

        $this->app->json([
            'message' => 'Déconnexion réussie.'
        ], 200);
    }
}
