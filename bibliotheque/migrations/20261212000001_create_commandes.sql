CREATE TABLE commandes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_client INTEGER NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'draft'
        CHECK (statut IN ('draft', 'validated', 'delivered', 'cancelled')),
    total DECIMAL(10, 2) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (id_client)
        REFERENCES utilisateurs(id)
        ON DELETE CASCADE
);

CREATE TABLE commande_lignes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_commande INTEGER NOT NULL,
    id_livre INTEGER NOT NULL,
    quantite INTEGER NOT NULL CHECK (quantite > 0),
    unit_price DECIMAL(10, 2) NOT NULL CHECK (unit_price >= 0),

    FOREIGN KEY (id_commande)
        REFERENCES commandes(id)
        ON DELETE CASCADE,

    FOREIGN KEY (id_livre)
        REFERENCES livres(id)
        ON DELETE RESTRICT,

    UNIQUE (id_commande, id_livre)
);