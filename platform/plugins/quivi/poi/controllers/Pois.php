<?php namespace Quivi\Poi\Controllers;

use Backend\Classes\Controller;
use BackendMenu;
use Flash;
use Quivi\Poi\Classes\PublicPreview;
use Quivi\Poi\Models\Poi;
use Redirect;
use Winter\Storm\Exception\ApplicationException;

class Pois extends Controller
{
    const DELETE_PERMISSION = 'quivi.poi.pois.delete';

    public $implement = [
        \Backend\Behaviors\ListController::class,
        \Backend\Behaviors\FormController::class,
    ];

    public $listConfig = 'config_list.yaml';
    public $formConfig = 'config_form.yaml';

    public function __construct()
    {
        parent::__construct();
        BackendMenu::setContext('Quivi.Poi', 'poi', 'pois');
    }

    /**
     * Filters whose options depend on another filter (see dependsOn in config_list.yaml).
     */
    protected $dependentFilters = [
        'region'   => ['province', 'city'],
        'province' => ['city'],
        'category' => ['type'],
    ];

    /**
     * When a parent filter changes, the Filter widget reloads the options of its
     * dependent filters but keeps their selected values in session, so the list
     * would stay filtered by a city outside the new region. Clear them before the
     * list refreshes (priority > the ListController handler).
     */
    public function listFilterExtendScopes($filter)
    {
        $filter->bindEvent('filter.update', function () use ($filter) {
            foreach ($this->dependentFilters[post('scopeName')] ?? [] as $child) {
                $filter->setScopeValue($child, null);
            }
        }, 100);

        $this->applyImportLink($filter);
    }

    /**
     * "Vedi i POI importati" on an import summary links to ?import=ID: show only
     * that batch, clearing the other filters kept in session that could hide some.
     */
    protected function applyImportLink($filter)
    {
        $importId = (int) get('import');
        // The scope is missing for users without the quivi.poi.imports permission.
        if (!$importId || request()->ajax() || !isset($filter->getScopes()['import'])) {
            return;
        }

        $import = \Quivi\Poi\Models\PoiImport::find($importId);
        if (!$import) {
            return;
        }

        foreach (array_keys($filter->getScopes()) as $scopeName) {
            $filter->setScopeValue($scopeName, null);
        }

        $filter->setScopeValue('import', [$import->id => $import->display_name]);
    }

    public function update($recordId = null)
    {
        $this->asExtension('FormController')->update($recordId);
    }

    public function update_onSave($recordId = null)
    {
        return $this->asExtension('FormController')->update_onSave($recordId);
    }

    /**
     * "Anteprima sul sito": the link is built on click and not in the form, because its
     * key depends on the slug, which can change with a save that doesn't reload the page.
     */
    public function preview($recordId = null)
    {
        $poi = Poi::find((int) $recordId);
        if (!$poi) {
            Flash::error('Il POI non esiste o è stato eliminato.');
            return Redirect::to($this->actionUrl(''));
        }

        $url = PublicPreview::url($poi);
        if (!$url) {
            Flash::error('Anteprima non disponibile: manca FRONTEND_URL nella configurazione (.env).');
            return Redirect::to($this->actionUrl('update', $poi->id));
        }

        return Redirect::away($url);
    }

    public function update_onDelete($recordId = null)
    {
        $this->checkCanDelete();

        return $this->asExtension('FormController')->update_onDelete($recordId);
    }

    /**
     * Row checkboxes only serve the bulk delete, so hide them from users who
     * can't delete. Columns are defined before the widget reads showCheckboxes.
     */
    public function listExtendColumns($list)
    {
        $list->showCheckboxes = $this->canDelete();
    }

    /**
     * Bulk delete from the list ("Elimina selezionati"). The button is hidden
     * without the permission, but the handler is reachable directly: guard it.
     */
    public function index_onDelete()
    {
        $this->checkCanDelete();

        return $this->asExtension('ListController')->index_onDelete();
    }

    /**
     * Protected so it isn't routable as a controller action; views still reach it.
     */
    protected function canDelete()
    {
        return $this->user && $this->user->hasAccess(self::DELETE_PERMISSION);
    }

    protected function checkCanDelete()
    {
        if (!$this->canDelete()) {
            throw new ApplicationException('Non hai il permesso di eliminare i POI.');
        }
    }
}
