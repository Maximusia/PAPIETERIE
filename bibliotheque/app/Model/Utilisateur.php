<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * Modèle ActiveRecord de la table utilisateurs.
 *
 * @property int    $id
 * @property string $nom
 * @property string $email
 * @property string $role
 */
class Utilisateur extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'utilisateurs');
    }
}
