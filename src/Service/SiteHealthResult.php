<?php

namespace App\Service;

/**
 * Resultat de la verification d'un site : fonctionne ou non, avec le retour de la requete a afficher en cas d'erreur.
 */
final readonly class SiteHealthResult
{
    /**
     * Regroupe l'etat du site et le detail de la reponse obtenue.
     */
    public function __construct(
        public bool $working,
        public string $details,
    ) {
    }
}
