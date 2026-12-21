<?php namespace Quivi\Poi\Controllers;

use Backend;
use Backend\Classes\Controller;
use BackendMenu;
use Flash;
use Quivi\Poi\Models\PoiSubmission;
use Redirect;
use Winter\Storm\Exception\ApplicationException;

/**
 * LiveMuseum > Proposte utenti: review of the POIs sent from the app. The drafts stay
 * private: they are out of the list and can't be opened from here.
 */
class PoiSubmissions extends Controller
{
    public $implement = [
        \Backend\Behaviors\ListController::class,
        \Backend\Behaviors\FormController::class,
    ];

    public $listConfig = 'config_list.yaml';
    public $formConfig = 'config_form.yaml';

    public $requiredPermissions = ['quivi.poi.submissions'];

    public function __construct()
    {
        parent::__construct();
        BackendMenu::setContext('Quivi.Poi', 'poi', 'poisubmissions');
    }

    public function listExtendQuery($query)
    {
        $query->sent()->with('user');
    }

    public function formExtendQuery($query)
    {
        $query->sent();
    }

    /**
     * After the review the proposal is only a record of what was sent: corrections go
     * on the POI.
     */
    public function formExtendFields($form)
    {
        if ($form->model->isPending()) {
            return;
        }

        $form->removeField('_geo_picker');

        foreach ($form->getFields() as $field) {
            $field->disabled = true;
        }
    }

    public function update_onSave($recordId = null)
    {
        $this->findPending($recordId);

        return $this->asExtension('FormController')->update_onSave($recordId);
    }

    /**
     * Proposals are history: rejected, never deleted.
     */
    public function update_onDelete($recordId = null)
    {
        throw new ApplicationException('Le proposte non si eliminano: usa il rifiuto.');
    }

    public function update_onApprove($recordId = null)
    {
        $this->saveCorrections($recordId);
        $poi = $this->findPending($recordId)->approve($this->user->id);

        Flash::success(sprintf('Proposta approvata: il POI "%s" (ID %d) è pubblico.', $poi->title, $poi->id));

        return Redirect::to(Backend::url('quivi/poi/poisubmissions'));
    }

    public function update_onReject($recordId = null)
    {
        $this->saveCorrections($recordId);
        $submission = $this->findPending($recordId);
        $submission->reject($submission->rejection_reason, $this->user->id);

        Flash::success('Proposta rifiutata.');

        return Redirect::to(Backend::url('quivi/poi/poisubmissions'));
    }

    /**
     * Both decisions first save what was changed in the form, without the message of
     * the Save button.
     */
    protected function saveCorrections($recordId)
    {
        $this->update_onSave($recordId);
        Flash::forget();
    }

    protected function findPending($recordId)
    {
        $submission = PoiSubmission::find((int) $recordId);

        if (!$submission || !$submission->isPending()) {
            throw new ApplicationException('La proposta non è più in revisione: ricarica la pagina.');
        }

        return $submission;
    }
}
