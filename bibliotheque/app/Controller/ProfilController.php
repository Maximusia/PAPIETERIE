<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class ProfilController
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

    private function definirMessage(string $type, string $message): void
    {
        $this->session->set('flash', [
            'type' => $type,
            'message' => $message
        ]);

        $this->session->commit();
    }

    public function index(): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        $profil = $this->db->runQuery(
            'SELECT id, nom, email, role
             FROM utilisateurs
             WHERE id = ?',
            [(int) $user['id']]
        )->fetch();

        if (!$profil) {
            $this->session->delete('utilisateur');
            $this->session->commit();
            $this->app->redirect('/connexion');
            return;
        }

        $this->app->render('profil/index', [
            'profil' => $profil
        ]);
    }

    public function modifier(): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        $this->verifierCsrf();

        $data = $this->app->request()->data;

        $nom = trim((string) ($data->nom ?? ''));
        $email = trim((string) ($data->email ?? ''));

        if (
            $nom === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $this->definirMessage(
                'error',
                'Veuillez saisir un nom et une adresse email valides.'
            );

            $this->app->redirect('/profil');
            return;
        }

        $existant = $this->db->runQuery(
            'SELECT id FROM utilisateurs
             WHERE email = ? AND id != ?',
            [$email, (int) $user['id']]
        )->fetch();

        if ($existant) {
            $this->definirMessage(
                'error',
                'Cette adresse email est déjà utilisée.'
            );

            $this->app->redirect('/profil');
            return;
        }

        $this->db->runQuery(
            'UPDATE utilisateurs
             SET nom = ?, email = ?
             WHERE id = ?',
            [$nom, $email, (int) $user['id']]
        );

        $user['nom'] = $nom;
        $user['email'] = $email;

        $this->session->set('utilisateur', $user);
        $this->definirMessage('success', 'Profil modifié avec succès.');

        $this->app->redirect('/profil');
    }

    public function modifierMotDePasse(): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        $this->verifierCsrf();

        $data = $this->app->request()->data;

        $ancien = (string) ($data->ancien_mot_de_passe ?? '');
        $nouveau = (string) ($data->nouveau_mot_de_passe ?? '');
        $confirmation = (string) ($data->confirmation ?? '');

        $compte = $this->db->runQuery(
            'SELECT mot_de_passe FROM utilisateurs WHERE id = ?',
            [(int) $user['id']]
        )->fetch();

        if (
            !$compte ||
            !password_verify($ancien, $compte['mot_de_passe'])
        ) {
            $this->definirMessage(
                'error',
                'Votre ancien mot de passe est incorrect.'
            );

            $this->app->redirect('/profil');
            return;
        }

        if (strlen($nouveau) < 8) {
            $this->definirMessage(
                'error',
                'Le nouveau mot de passe doit contenir au moins 8 caractères.'
            );

            $this->app->redirect('/profil');
            return;
        }

        if ($nouveau !== $confirmation) {
            $this->definirMessage(
                'error',
                'Les deux nouveaux mots de passe ne correspondent pas.'
            );

            $this->app->redirect('/profil');
            return;
        }

        $hash = password_hash($nouveau, PASSWORD_DEFAULT);

        $this->db->runQuery(
            'UPDATE utilisateurs
             SET mot_de_passe = ?
             WHERE id = ?',
            [$hash, (int) $user['id']]
        );

        $this->definirMessage(
            'success',
            'Mot de passe modifié avec succès.'
        );

        $this->app->redirect('/profil');
    }
}
