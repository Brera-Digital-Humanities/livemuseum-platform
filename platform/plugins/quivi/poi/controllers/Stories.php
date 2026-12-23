<?php namespace Quivi\Poi\Controllers;

use Backend\Classes\Controller;
use BackendMenu;
use Flash;
use Quivi\Poi\Classes\PublicPreview;
use Quivi\Poi\Models\Story;
use Redirect;

/**
 * LiveMuseum > Schede editoriali: list of all editorial sheets. A sheet is also
 * created and opened from the "Scheda editoriale" tab of its POI.
 */
class Stories extends Controller
{
    public $implement = [
        \Backend\Behaviors\ListController::class,
        \Backend\Behaviors\FormController::class,
    ];

    public $listConfig = 'config_list.yaml';
    public $formConfig = 'config_form.yaml';

    public $requiredPermissions = ['quivi.poi.stories'];

    /**
     * The form views use the "form-with-sidebar" layout, which brings its own
     * padding: without this body class the sidebar is shifted up and to the right.
     * Not set on the list, which needs the default padding.
     */
    const FORM_BODY_CLASS = 'compact-container';

    public function __construct()
    {
        parent::__construct();
        BackendMenu::setContext('Quivi.Poi', 'poi', 'stories');
    }

    /**
     * The POI form links to create?poi=ID: open the POI's sheet if it already
     * has one, otherwise start a new sheet with the POI preselected.
     */
    public function create()
    {
        $poiId = (int) get('poi');
        if ($poiId && ($story = Story::where('poi_id', $poiId)->first())) {
            return Redirect::to($this->actionUrl('update', $story->id));
        }

        $this->bodyClass = self::FORM_BODY_CLASS;
        $this->addFeaturedImagePicker();

        return $this->asExtension('FormController')->create();
    }

    public function update($recordId = null)
    {
        $this->bodyClass = self::FORM_BODY_CLASS;
        $this->addFeaturedImagePicker();

        return $this->asExtension('FormController')->update($recordId);
    }

    /**
     * "Metti in evidenza" under every image of the form, to make it the featured image
     */
    protected function addFeaturedImagePicker()
    {
        $this->addJs('/plugins/quivi/poi/assets/js/story-featured-image.js', 'quivi-poi-1');
        $this->addCss('/plugins/quivi/poi/assets/css/story-featured-image.css', 'quivi-poi-1');
    }

    /**
     * "Anteprima sul sito": the page of the POI, which shows its sheet. Built on click
     * like the one of the POI form (see Pois::preview()).
     */
    public function preview($recordId = null)
    {
        $story = Story::find((int) $recordId);
        if (!$story) {
            Flash::error('La scheda editoriale non esiste.');
            return Redirect::to($this->actionUrl(''));
        }

        $url = $story->poi ? PublicPreview::url($story->poi) : null;
        if (!$url) {
            Flash::error($story->poi
                ? 'Anteprima non disponibile: manca FRONTEND_URL nella configurazione (.env).'
                : 'La scheda non è associata a un POI, quindi sul sito non ha una pagina. Associala e salva, oppure usa l\'anteprima interna.');
            return Redirect::to($this->actionUrl('update', $story->id));
        }

        return Redirect::away($url);
    }

    /**
     * @var array|null Ids of soft-deleted POIs that have a sheet (list column "POI")
     */
    protected $deletedPoiIds;

    /**
     * The list's POI title comes from a subquery that doesn't skip trashed POIs:
     * the column partial uses this not to link to a deleted POI. One query per list.
     */
    protected function isPoiDeleted($poiId)
    {
        if ($this->deletedPoiIds === null) {
            $this->deletedPoiIds = array_flip(\Db::table('quivi_poi_pois as p')
                ->join('quivi_poi_stories as s', 's.poi_id', '=', 'p.id')
                ->whereNotNull('p.deleted_at')
                ->pluck('p.id')
                ->all());
        }

        return isset($this->deletedPoiIds[(int) $poiId]);
    }

    public function formExtendModel($model)
    {
        $poiId = (int) get('poi');
        if (!$model->exists && $poiId && !$model->poi_id) {
            $model->poi_id = $poiId;
        }

        return $model;
    }
}
