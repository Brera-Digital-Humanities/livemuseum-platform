<?php namespace Quivi\Poi\Controllers;

use Backend\Classes\Controller;
use BackendMenu;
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

        return $this->asExtension('FormController')->create();
    }

    public function update($recordId = null)
    {
        $this->bodyClass = self::FORM_BODY_CLASS;

        return $this->asExtension('FormController')->update($recordId);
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
