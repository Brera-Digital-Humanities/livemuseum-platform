<?php namespace Quivi\Poi\Classes;

use Backend;
use BackendAuth;
use Quivi\Poi\Models\Story;
use Redirect;
use Response;

/**
 * Preview of an editorial sheet, for backend users: GET /anteprima/schede/{id}
 * (route in routes.php). Shows drafts too, with the same data the app gets from
 * the API (Story::toApiArray(), POI detail), so what you see is what the app
 * receives. The page itself is views/story_preview.php.
 */
class StoryPreview
{
    const PERMISSION = 'quivi.poi.stories';

    public static function url($storyId)
    {
        return url('anteprima/schede/' . (int) $storyId);
    }

    public function show($id)
    {
        if (!BackendAuth::check()) {
            // Back here after the backend login (Backend::redirectIntended)
            return Redirect::guest(Backend::url('backend/auth/signin'));
        }

        if (!BackendAuth::getUser()->hasAccess(self::PERMISSION)) {
            return $this->page('Accesso negato', '<p>Non hai il permesso di vedere le schede editoriali.</p>', 403);
        }

        $story = Story::with('tags')->find((int) $id);
        if (!$story) {
            return $this->page('Scheda non trovata', '<p>La scheda #' . (int) $id . ' non esiste.</p>', 404);
        }

        // POI as returned by the API detail (null if missing or deleted)
        $poi = $story->poi_id && function_exists('lmMockPoi') ? lmMockPoi($story->poi_id) : null;

        $html = $this->render(plugins_path('quivi/poi/views/story_preview.php'), [
            'story' => $story,
            'data' => $story->toApiArray(),
            'poi' => $poi,
            'editUrl' => Backend::url('quivi/poi/stories/update/' . $story->id),
            'poiUrl' => $story->poi_id ? Backend::url('quivi/poi/pois/update/' . $story->poi_id) : null,
        ]);

        return $this->noIndex(Response::make($html, 200));
    }

    protected function render($view, array $vars)
    {
        extract($vars);
        ob_start();
        try {
            include $view;
        }
        finally {
            $html = ob_get_clean();
        }

        return $html;
    }

    protected function page($title, $body, $status)
    {
        $html = '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<title>' . e($title) . '</title></head><body style="font-family:system-ui,sans-serif;padding:40px">'
            . '<h1>' . e($title) . '</h1>' . $body . '</body></html>';

        return $this->noIndex(Response::make($html, $status));
    }

    protected function noIndex($response)
    {
        $response->header('X-Robots-Tag', 'noindex, nofollow');
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }
}
