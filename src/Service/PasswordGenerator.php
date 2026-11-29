<?php

namespace App\Service;

/**
 * Genere des mots de passe aleatoires (bases de donnees, utilisateurs des sites).
 */
class PasswordGenerator
{
    /**
     * Caracteres autorises : lettres et chiffres, sans les caracteres faciles a confondre (l, I, O, 0, 1).
     */
    private const string ALLOWED_CHARACTERS = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Genere un mot de passe aleatoire de la longueur demandee.
     */
    public function generatePassword(int $length = 24): string
    {
        $password = '';

        // Tirage d'un caractere aleatoire a chaque tour jusqu'a atteindre la longueur demandee
        for ($characterIndex = 0; $characterIndex < $length; ++$characterIndex) {
            $password .= self::ALLOWED_CHARACTERS[random_int(0, strlen(self::ALLOWED_CHARACTERS) - 1)];
        }

        return $password;
    }
}
