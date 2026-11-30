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

        return $this->asExtension('FormController')->create();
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
