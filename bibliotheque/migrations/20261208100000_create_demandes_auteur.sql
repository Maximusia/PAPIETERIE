CREATE TABLE IF NOT EXISTS demandes_auteur (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_utilisateur INTEGER NOT NULL,
    statut TEXT NOT NULL DEFAULT 'en_attente'
        CHECK (statut IN ('en_attente', 'acceptee', 'refusee')),
    date_demande TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    date_decision TEXT,

    FOREIGN KEY (id_utilisateur)
        REFERENCES utilisateurs(id)
        ON DELETE CASCADE
);