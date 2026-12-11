<?php

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

class CommandeController
{
    protected Engine $app;
    protected SimplePdo $db;
    protected Session $session;

    public function __construct(Engine $app, SimplePdo $db, Session $session)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
    }

    /**
     * Envoie une réponse JSON sans retourner le résultat de Engine::json().
     */
    private function repondre(mixed $data, int $status = 200): null
    {
        $this->app->json($data, $status);

        return null;
    }
    /**
     * @return array<string, mixed>|null
     */
    private function utilisateur(): ?array
    {
        $utilisateur = $this->session->get('utilisateur');

        return is_array($utilisateur) ? $utilisateur : null;
    }

    private function estAdministrateur(): bool
    {
        return ($this->utilisateur()['role'] ?? '') === 'administrateur';
    }

    /**
     * @return array<string, mixed>|false
     */
    private function commande(int $id)
    {
        return $this->db->runQuery(
            "SELECT c.*, u.nom AS client_nom, u.email AS client_email
             FROM commandes c
             JOIN utilisateurs u ON u.id = c.id_client
             WHERE c.id = ?",
            [$id]
        )->fetch();
    }

    // GET /api/commandes
    public function apiIndex(): null
    {
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }

        if ($this->estAdministrateur()) {
            $commandes = $this->db->runQuery(
                "SELECT c.*, u.nom AS client_nom, u.email AS client_email
                 FROM commandes c
                 JOIN utilisateurs u ON u.id = c.id_client
                 ORDER BY c.created_at DESC"
            )->fetchAll();
        } elseif (($user['role'] ?? '') === 'lecteur') {
            $commandes = $this->db->runQuery(
                "SELECT *
                 FROM commandes
                 WHERE id_client = ?
                 ORDER BY created_at DESC",
                [$user['id']]
            )->fetchAll();
        } else {
            return $this->repondre(['message' => 'AccÃ¨s non autorisÃ©.'], 403);
        }

        return $this->repondre($commandes);
    }

    // GET /api/commandes/@id
    public function apiShow(string $id): null
    {
        $id = (int) $id;
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }
        if (!$this->estAdministrateur() && ($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'AccÃ¨s non autorisÃ©.'], 403);
        }

        $commande = $this->commande((int) $id);

        if (!$commande) {
            return $this->repondre(['message' => 'Commande introuvable.'], 404);
        }

        if (
            !$this->estAdministrateur()
            && (int) $commande['id_client'] !== (int) $user['id']
        ) {
            return $this->repondre(['message' => 'AccÃ¨s non autorisÃ©.'], 403);
        }

        $lignes = $this->db->runQuery(
            "SELECT cl.*, l.title AS livre_titre
             FROM commande_lignes cl
             JOIN livres l ON l.id = cl.id_livre
             WHERE cl.id_commande = ?",
            [(int) $id]
        )->fetchAll();

        $commande['lignes'] = $lignes;

        return $this->repondre($commande);
    }

    // PUT /api/commandes/@id/statut
    public function updateStatus(string $id): null
    {
        $id = (int) $id;
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }
        if (!$this->estAdministrateur() && ($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'AccÃ¨s non autorisÃ©.'], 403);
        }

        $commande = $this->commande((int) $id);

        if (!$commande) {
            return $this->repondre(['message' => 'Commande introuvable.'], 404);
        }

        $estProprietaire = (int) $commande['id_client'] === (int) $user['id'];

        if (!$this->estAdministrateur() && !$estProprietaire) {
            return $this->repondre(['message' => 'Vous ne pouvez pas modifier cette commande.'], 403);
        }

        $nouveauStatut = $this->app->request()->data->statut ?? '';

        $transitionAutorisee = false;

        if (
            ($user['role'] ?? '') === 'lecteur'
            && $estProprietaire
            && $commande['statut'] === 'draft'
            && $nouveauStatut === 'validated'
        ) {
            $transitionAutorisee = true;
        }

        if (
            $this->estAdministrateur()
            && $commande['statut'] === 'validated'
            && $nouveauStatut === 'delivered'
        ) {
            $transitionAutorisee = true;
        }

        if (!$transitionAutorisee) {
            return $this->repondre([
                'message' => 'Cette transition de statut est interdite.'
            ], 400);
        }

        $this->db->runQuery(
            "UPDATE commandes
     SET statut = ?, updated_at = CURRENT_TIMESTAMP
     WHERE id = ? AND statut = ?",
            [$nouveauStatut, (int) $id, $commande['statut']]
        );

        $commandeVerifiee = $this->commande((int) $id);

        if (!$commandeVerifiee || $commandeVerifiee['statut'] !== $nouveauStatut) {
            return $this->repondre([
                'message' => 'La commande a Ã©tÃ© modifiÃ©e entre-temps.'
            ], 409);
        }

        return $this->repondre([
            'message' => 'Statut de la commande mis Ã  jour.',
            'statut' => $nouveauStatut
        ]);
    }

    // POST /api/commandes/@id/annuler
    public function cancel(string $id): null
    {
        $id = (int) $id;
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }
        if (!$this->estAdministrateur() && ($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'AccÃ¨s non autorisÃ©.'], 403);
        }

        $commande = $this->commande((int) $id);

        if (!$commande) {
            return $this->repondre(['message' => 'Commande introuvable.'], 404);
        }

        $estProprietaire = (int) $commande['id_client'] === (int) $user['id'];
        $statut = $commande['statut'];

        $annulationAutorisee = false;

        if (
            ($user['role'] ?? '') === 'lecteur'
            && $estProprietaire
            && $statut === 'draft'
        ) {
            $annulationAutorisee = true;
        }

        if (
            $this->estAdministrateur()
            && in_array($statut, ['draft', 'validated'], true)
        ) {
            $annulationAutorisee = true;
        }

        if (!$annulationAutorisee) {
            return $this->repondre([
                'message' => 'Vous ne pouvez pas annuler cette commande.'
            ], 403);
        }

        $this->db->runQuery(
            "UPDATE commandes
     SET statut = 'cancelled', updated_at = CURRENT_TIMESTAMP
     WHERE id = ? AND statut = ?",
            [(int) $id, $statut]
        );

        $commandeVerifiee = $this->commande((int) $id);

        if (!$commandeVerifiee || $commandeVerifiee['statut'] !== 'cancelled') {
            return $this->repondre([
                'message' => 'La commande a Ã©tÃ© modifiÃ©e entre-temps.'
            ], 409);
        }

        return $this->repondre([
            'message' => 'Commande annulÃ©e.',
            'statut' => 'cancelled'
        ]);
    }

    // POST /api/commandes
    // Cree une commande avec plusieurs livres.
    public function store(): null
    {
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'Acces reserve aux lecteurs.'], 403);
        }

        $data = $this->app->request()->data;
        $lignes = $data->lignes ?? null;

        if (!is_array($lignes) || count($lignes) === 0) {
            return $this->repondre([
                'message' => 'La commande doit contenir au moins un livre.'
            ], 400);
        }

        $livres = [];

        foreach ($lignes as $ligne) {
            $idLivre = (int) ($ligne->id_livre ?? $ligne['id_livre'] ?? 0);
            $quantite = (int) ($ligne->quantite ?? $ligne['quantite'] ?? 0);

            if ($idLivre <= 0 || $quantite <= 0 || isset($livres[$idLivre])) {
                return $this->repondre([
                    'message' => 'Chaque livre doit avoir un identifiant et une quantite valide. Les doublons sont interdits.'
                ], 400);
            }

            $livres[$idLivre] = $quantite;
        }

        try {
            $idCommande = $this->db->transaction(function ($db) use ($user, $livres) {
                $db->runQuery(
                    "INSERT INTO commandes (id_client, statut, total)
                     VALUES (?, 'draft', 0)",
                    [(int) $user['id']]
                );

                $id = (int) $db->lastInsertId();

                foreach ($livres as $idLivre => $quantite) {
                    $livre = $db->runQuery(
                        "SELECT prix FROM livres WHERE id = ?",
                        [$idLivre]
                    )->fetch();

                    if (!$livre) {
                        throw new \DomainException("Livre introuvable : " . $idLivre);
                    }

                    $db->runQuery(
                        "INSERT INTO commande_lignes
                         (id_commande, id_livre, quantite, unit_price)
                         VALUES (?, ?, ?, ?)",
                        [$id, $idLivre, $quantite, $livre['prix']]
                    );
                }

                $db->runQuery(
                    "UPDATE commandes
                     SET total = (
                         SELECT COALESCE(SUM(quantite * unit_price), 0)
                         FROM commande_lignes
                         WHERE id_commande = ?
                     ),
                     updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?",
                    [$id, $id]
                );

                return $id;
            });

            return $this->repondre([
                'message' => 'Commande creee avec succes.',
                'id' => $idCommande
            ], 201);
        } catch (\DomainException $e) {
            return $this->repondre(['message' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            return $this->repondre([
                'message' => 'Impossible de creer la commande.'
            ], 500);
        }
    }

    // PUT /api/commandes/@id/lignes
    // Ajoute un livre ou modifie sa quantite.
    public function updateLine(string $id): null
    {
        $id = (int) $id;
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'Acces reserve aux lecteurs.'], 403);
        }

        $commande = $this->commande((int) $id);

        if (!$commande) {
            return $this->repondre(['message' => 'Commande introuvable.'], 404);
        }

        if ((int) $commande['id_client'] !== (int) $user['id']) {
            return $this->repondre(['message' => 'Acces interdit.'], 403);
        }

        if ($commande['statut'] !== 'draft') {
            return $this->repondre([
                'message' => 'Seules les commandes en brouillon peuvent etre modifiees.'
            ], 400);
        }

        $data = $this->app->request()->data;
        $idLivre = (int) ($data->id_livre ?? 0);
        $quantite = (int) ($data->quantite ?? 0);

        if ($idLivre <= 0 || $quantite <= 0) {
            return $this->repondre([
                'message' => 'Identifiant du livre et quantite valides obligatoires.'
            ], 400);
        }

        try {
            $this->db->transaction(function ($db) use ($id, $idLivre, $quantite) {
                $livre = $db->runQuery(
                    "SELECT prix FROM livres WHERE id = ?",
                    [$idLivre]
                )->fetch();

                if (!$livre) {
                    throw new \DomainException('Livre introuvable.');
                }

                $ligne = $db->runQuery(
                    "SELECT id FROM commande_lignes
                     WHERE id_commande = ? AND id_livre = ?",
                    [(int) $id, $idLivre]
                )->fetch();

                if ($ligne) {
                    $db->runQuery(
                        "UPDATE commande_lignes SET quantite = ?
                         WHERE id = ?",
                        [$quantite, $ligne['id']]
                    );
                } else {
                    $db->runQuery(
                        "INSERT INTO commande_lignes
                         (id_commande, id_livre, quantite, unit_price)
                         VALUES (?, ?, ?, ?)",
                        [(int) $id, $idLivre, $quantite, $livre['prix']]
                    );
                }

                $db->runQuery(
                    "UPDATE commandes
                     SET total = (
                         SELECT COALESCE(SUM(quantite * unit_price), 0)
                         FROM commande_lignes
                         WHERE id_commande = ?
                     ),
                     updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND statut = 'draft'",
                    [(int) $id, (int) $id]
                );
            });

            return $this->repondre([
                'message' => 'Ligne de commande mise a jour.'
            ]);
        } catch (\DomainException $e) {
            return $this->repondre(['message' => $e->getMessage()], 404);
        } catch (\Throwable $e) {
            return $this->repondre([
                'message' => 'Impossible de modifier la ligne.'
            ], 500);
        }
    }

    // DELETE /api/commandes/@id/lignes/@idLivre
    public function deleteLine(string $id, int $idLivre): null
    {
        $id = (int) $id;
        $idLivre = (int) $idLivre;
        $user = $this->utilisateur();

        if (!$user) {
            return $this->repondre(['message' => 'Connexion requise.'], 401);
        }

        if (($user['role'] ?? '') !== 'lecteur') {
            return $this->repondre(['message' => 'Acces reserve aux lecteurs.'], 403);
        }

        $commande = $this->commande((int) $id);

        if (!$commande) {
            return $this->repondre(['message' => 'Commande introuvable.'], 404);
        }

        if ((int) $commande['id_client'] !== (int) $user['id']) {
            return $this->repondre(['message' => 'Acces interdit.'], 403);
        }

        if ($commande['statut'] !== 'draft') {
            return $this->repondre([
                'message' => 'Seules les commandes en brouillon peuvent etre modifiees.'
            ], 400);
        }

        try {
            $this->db->transaction(function ($db) use ($id, $idLivre) {
                $db->runQuery(
                    "DELETE FROM commande_lignes
                     WHERE id_commande = ? AND id_livre = ?",
                    [(int) $id, (int) $idLivre]
                );

                $db->runQuery(
                    "UPDATE commandes
                     SET total = (
                         SELECT COALESCE(SUM(quantite * unit_price), 0)
                         FROM commande_lignes
                         WHERE id_commande = ?
                     ),
                     updated_at = CURRENT_TIMESTAMP
                     WHERE id = ? AND statut = 'draft'",
                    [(int) $id, (int) $id]
                );
            });

            return $this->repondre([
                'message' => 'Livre retire de la commande.'
            ]);
        } catch (\Throwable $e) {
            return $this->repondre([
                'message' => 'Impossible de supprimer la ligne.'
            ], 500);
        }
    }
    /**
     * Afficher la page des commandes.
     */
    public function page(): void
    {
        $user = $this->utilisateur();

        if (!$user) {
            $this->app->redirect('/connexion');
            return;
        }

        $role = $user['role'] ?? '';

        if (!in_array($role, ['lecteur', 'administrateur'], true)) {
            $this->app->response()->status(403);
            $this->app->render('errors/403');
            return;
        }

        $livres = $this->db->runQuery(
            'SELECT id, title, prix
         FROM livres
         ORDER BY title ASC'
        )->fetchAll();

        $this->app->render('commandes/index', [
            'livres' => $livres,
            'utilisateur' => $user
        ]);
    }
}
