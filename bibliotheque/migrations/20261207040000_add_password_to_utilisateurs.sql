-- Ajouter le mot de passe des utilisateurs
ALTER TABLE utilisateurs
ADD COLUMN mot_de_passe TEXT;