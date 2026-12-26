<?php

namespace App\Enums\Employee;

enum TransferHistory: string
{
    case Mutation = 'MUTATION';
    case Promotion = 'PROMOTION';
    case Demotion = 'DEMOTION';
    case StatusChange = 'EMPSTATUSCHANGE';
    case Rehire = 'REHIRE';
    case Termination = 'TERMINATION';
    case EntityTransfer = 'ENTITYTRANSFER';
    case PersonalUpdate = 'PERSONALUPDATE';

    public function label()
    {
        return match ($this) {
            self::Mutation => 'Mutation',
            self::Promotion => 'Promotion',
            self::Demotion => 'Demotion',
            self::StatusChange => 'Employee Status Change',
            self::Rehire => 'Rehire',
            self::Termination => 'Termination',
            self::EntityTransfer => 'Entity Transfer',
            self::PersonalUpdate => 'Personal Update'
        };
    }
}
