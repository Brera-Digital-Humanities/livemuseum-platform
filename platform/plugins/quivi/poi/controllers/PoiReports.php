<?php namespace Quivi\Poi\Controllers;

use Backend\Behaviors\ListController;
use Backend\Classes\Controller;
use BackendMenu;

class PoiReports extends Controller
{
    public $implement = [ListController::class];
    public $listConfig = 'config_list.yaml';
    public $requiredPermissions = ['quivi.poi.reports'];

    public function __construct()
    {
        parent::__construct();
        BackendMenu::setContext('Quivi.Poi', 'poi', 'poireports');
    }
}
