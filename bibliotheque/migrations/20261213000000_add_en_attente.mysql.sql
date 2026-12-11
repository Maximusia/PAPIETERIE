ALTER TABLE lectures
    MODIFY COLUMN statut VARCHAR(20) NOT NULL DEFAULT 'en_cours',
    ADD CONSTRAINT ck_lectures_statut_en_attente
        CHECK (statut IN ('en_cours', 'en_attente', 'termine'));

ALTER TABLE lectures_details
    MODIFY COLUMN statut VARCHAR(20) NOT NULL DEFAULT 'en_cours',
    ADD CONSTRAINT ck_lectures_details_statut_en_attente
        CHECK (statut IN ('en_cours', 'en_attente', 'termine'));
