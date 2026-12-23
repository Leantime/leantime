<?php

namespace Leantime\Domain\Api\Controllers;

use Leantime\Core\Controller\Controller;
use Leantime\Domain\Api\Services\I18n as I18nService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Class I18n
 *
 * This class handles attaching the language file to JavaScript.
 */
class I18n extends Controller
{
    private I18nService $i18nService;

    /**
     * init - initialize private variables
     */
    public function init(I18nService $i18nService): void
    {
        $this->i18nService = $i18nService;
    }

    /**
     * Attach the language file to javascript
     *
     * The page asks for this file with the version of its content (?v=). When that is the content
     * sent back, the browser keeps it; any change gives the file a new address. With another version
     * or none, the answer is not kept, so no address is ever tied to words that don't belong to it.
     *
     * @todo refactor to remove user timezone and timeformat and move to user settings
     *
     * @param  array  $params  or body of the request.
     *
     * @throws \Exception
     */
    public function get(array $params): Response
    {
        $payload = $this->i18nService->buildJsDictionary();

        $response = new Response($payload, 200);

        $response->headers->set('Content-Type', 'application/javascript');
        $response->headers->set('Pragma', 'public');

        // Private: the file holds the person's own date, time and timezone settings.
        if (($params['v'] ?? null) === $this->i18nService->jsDictionaryVersion($payload)) {
            $response->headers->set('Cache-Control', 'private, max-age=31536000, immutable');
        }

        return $response;
    }
}
