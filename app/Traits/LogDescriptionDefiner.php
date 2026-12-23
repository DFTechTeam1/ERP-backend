<?php

namespace App\Traits;

trait LogDescriptionDefiner
{
    public function getDescription(string $type)
    {
        if ($type === 'updated') {
            return 'Update this model';
        } elseif ($type === 'created') {
            return 'This model has been created';
        }

        return $type;
    }
}
