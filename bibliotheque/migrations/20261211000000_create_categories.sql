CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nom VARCHAR(255) NOT NULL UNIQUE,
    description TEXT
);

-- Ajoute la colonne de catégorie à la table des livres si elle n'existe pas encore.
ALTER TABLE livres ADD COLUMN id_categorie INTEGER REFERENCES categories(id) ON DELETE SET NULL;

INSERT INTO categories (nom, description) VALUES
('Roman', 'Œuvres de fiction narratives'),
('Poésie', 'Recueils de poèmes'),
('Science-Fiction', 'Romans d''anticipation et de science-fiction'),
('Biographie', 'Récits de vie');
