<?php
new AdaptativeView('analyze', function($data, PanelTemplate $t) {
	return new \selling\AnalyzeUi()->getPlantSales($data->eStructure, $data->e, $data->switchComposition, $data->year, $data->yearCompare, $data->cItemTurnover, $data->cItemTurnoverCompare, $data->cItemVolume, $data->cItemVolumeCompare, $data->cItemYear, $data->ccItemCustomer, $data->cItemType, $data->cItemMonth, $data->cItemMonthBefore, $data->cItemWeek, $data->cItemWeekBefore, $data->search);
});
?>
