<?php

namespace App\Service;

use App\Entity\Site;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Verifie que les sites repondent : une requete HTTP (curl) par site, le site fonctionne si la reponse est un code 200.
 *
 * La requete est envoyee a Apache sur ce serveur (127.0.0.1) avec le domaine du site dans l'en-tete Host :
 * on teste ainsi le vhost du site meme si son domaine ne pointe pas encore vers le serveur.
 * Les redirections ne sont pas suivies, comme curl par defaut.
 */
class SiteHealthChecker
{
    /**
     * Temps maximum accorde a chaque site pour repondre, en secondes.
     */
    private const int TIMEOUT_SECONDS = 5;

    /**
     * Nombre maximum de caracteres de la reponse gardes pour l'affichage.
     */
    private const int MAX_BODY_LENGTH = 400;

    /**
     * Recoit le client HTTP (curl) et le port HTTP d'Apache.
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(int:APACHE_HTTP_PORT)%')]
        private readonly int $httpPort,
    ) {
    }

    /**
     * Verifie tous les sites donnes en parallele (les sites suspendus ne sont pas verifies).
     * Retourne les resultats indexes par identifiant de site.
     *
     * @param Site[] $sites
     *
     * @return array<int, SiteHealthResult>
     */
    public function checkSites(array $sites): array
    {
        $responses = [];

        // Envoi de toutes les requetes d'un coup : elles s'executent en parallele, la page n'attend pas site par site
        foreach ($sites as $site) {
            // Si le site est suspendu, il affiche volontairement la page "site suspendu" : pas de verification
            if ($site->isSuspended()) {
                continue;
            }

            $responses[(int) $site->getId()] = $this->httpClient->request('GET', sprintf('http://127.0.0.1:%d/', $this->httpPort), [
                'headers' => ['Host' => $site->getDomain()],
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ]);
        }

        $results = [];

        // Lecture des reponses une par une, une erreur reseau donne un resultat en erreur au lieu de casser la page
        foreach ($responses as $siteId => $response) {
            // Lecture du code et du contenu de la reponse
            try {
                $statusCode = $response->getStatusCode();
                $body = $response->getContent(false);
            } catch (ExceptionInterface $exception) {
                $results[$siteId] = new SiteHealthResult(false, 'Aucune reponse : '.$exception->getMessage());
                continue;
            }

            // Si le code est 200, le site fonctionne, sinon on garde le code et le debut de la reponse pour l'afficher
            if (200 === $statusCode) {
                $results[$siteId] = new SiteHealthResult(true, 'HTTP 200');
            } else {
                $results[$siteId] = new SiteHealthResult(false, $this->describeErrorResponse($statusCode, $response->getHeaders(false), $body));
            }
        }

        return $results;
    }

    /**
     * Construit le texte affiche pour une reponse qui n'est pas en 200 : code HTTP, redirection eventuelle et debut du contenu.
     *
     * @param array<string, list<string>> $headers
     */
    private function describeErrorResponse(int $statusCode, array $headers, string $body): string
    {
        $details = 'HTTP '.$statusCode;

        // Si la reponse est une redirection, on indique vers ou elle pointe
        if (isset($headers['location'][0])) {
            $details .= "\nRedirection vers : ".$headers['location'][0];
        }

        $bodyExcerpt = trim(mb_substr($body, 0, self::MAX_BODY_LENGTH));

        // Si la reponse a un contenu, on en affiche le debut
        if ('' !== $bodyExcerpt) {
            $details .= "\n\nDébut de la réponse :\n".$bodyExcerpt;
        }

        return $details;
    }
}
