SET FOREIGN_KEY_CHECKS = 0;

RENAME TABLE lectures TO lectures_legacy;

CREATE TABLE lectures (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_lecteur INT NOT NULL,
    role_lecteur VARCHAR(50) NOT NULL DEFAULT 'lecteur',
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT ck_lectures_statut CHECK (statut IN ('en_cours', 'termine')),
    CONSTRAINT fk_lectures_utilisateur FOREIGN KEY (id_lecteur, role_lecteur)
        REFERENCES utilisateurs(id, role) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE lectures_details (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_lecture INT UNSIGNED NOT NULL,
    id_livre INT NOT NULL,
    statut VARCHAR(20) NOT NULL DEFAULT 'en_cours',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lecture_livre (id_lecture, id_livre),
    CONSTRAINT ck_lectures_details_statut CHECK (statut IN ('en_cours', 'termine')),
    CONSTRAINT fk_lecture_detail_lecture FOREIGN KEY (id_lecture)
        REFERENCES lectures(id) ON DELETE CASCADE,
    CONSTRAINT fk_lecture_detail_livre FOREIGN KEY (id_livre)
        REFERENCES livres(id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT INTO lectures (
    id_lecteur, role_lecteur, statut, created_at, updated_at
)
SELECT
    id_lecteur,
    role_lecteur,
    CASE
        WHEN SUM(CASE WHEN statut = 'termine' THEN 1 ELSE 0 END) = COUNT(*)
        THEN 'termine'
        ELSE 'en_cours'
    END,
    MIN(created_at),
    MAX(updated_at)
FROM lectures_legacy
GROUP BY id_lecteur, role_lecteur;

INSERT INTO lectures_details (
    id_lecture, id_livre, statut, created_at, updated_at
)
SELECT
    lectures.id,
    lectures_legacy.id_livre,
    lectures_legacy.statut,
    lectures_legacy.created_at,
    lectures_legacy.updated_at
FROM lectures_legacy
INNER JOIN lectures ON lectures.id_lecteur = lectures_legacy.id_lecteur;

DROP TABLE lectures_legacy;

SET FOREIGN_KEY_CHECKS = 1;
