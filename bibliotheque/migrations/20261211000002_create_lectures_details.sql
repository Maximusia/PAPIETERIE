CREATE TABLE IF NOT EXISTS lectures_details (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    id_lecture INTEGER NOT NULL,
    id_livre INTEGER NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    UNIQUE (id_lecture, id_livre),

    FOREIGN KEY (id_lecture)
        REFERENCES lectures(id)
        ON DELETE CASCADE,

    FOREIGN KEY (id_livre)
        REFERENCES livres(id)
        ON DELETE CASCADE
);