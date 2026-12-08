<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;

/**
 * Modèle ActiveRecord de la table livres.
 *
 * @property int         $id
 * @property string      $title
 * @property int         $id_auteur
 * @property string      $role_auteur
 * @property string|null $content
 * @property string|null $created_at
 * @property string|null $updated_at
 */
class Livre extends ActiveRecord
{
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'livres');
    }
}
