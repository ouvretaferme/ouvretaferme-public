<?php
new \product\ProductPage(fn($data) => \structure\StructureLib::connectByIds(\product\Product::model(), [INPUT('id')]))
	->read('analyze', function($data) {

		$data->e['structure']->validate('canAnalyzeCommercialisation');

		$data->search = \selling\AnalyzeLib::getSearch($data->e['structure']);

		$data->year = GET('year', 'int', \Clock::year());
		[$years] = \selling\AnalyzeLib::getYears($data->e['structure']);
		$data->yearCompare = \selling\AnalyzeLib::getYearCompare($years, $data->year, GET('compare', '?int'));

		if(in_array(GET('chart'), [\structure\Member::TURNOVER, \structure\Member::QUANTITY])) {
			\structure\MemberLib::setView('viewAnalyzeChart', $data->e['structure'], GET('chart'));
		}

		$data->family = ($data->e['variants'] > 0);

		$data->cItemUnit = \selling\AnalyzeLib::getProductUnits($data->e, $data->year, $data->search, $data->family);

		$eUnitAsked = GET('unit', 'product\Unit');
		$key = $eUnitAsked->empty() ? 0 : $eUnitAsked['id'];

		// La fiche écrit le nom de l'unité, dont l'adresse ne donne que l'id : elle se prend dans les ventes, qui la portent entière
		if($data->cItemUnit->offsetExists($key)) {
			$data->eUnit = $data->cItemUnit[$key]['unit'];
		} else {
			$data->eUnit = $data->cItemUnit->notEmpty() ? $data->cItemUnit->first()['unit'] : new \product\Unit();
		}

		$data->search->set('unit', $data->eUnit);

		$data->switchComposition = \selling\ItemLib::containsProductIngredient($data->e);

		$data->cItemYear = \selling\AnalyzeLib::getProductYear($data->e['structure'], $data->e, $data->year, $data->search, $data->family);

		$data->ccItemCustomer = \selling\AnalyzeLib::getProductCustomers($data->e, $data->year, $data->search, $data->family, $data->yearCompare);
		$data->cItemType = \selling\AnalyzeLib::getProductTypes($data->e, $data->year, $data->search, $data->family, $data->yearCompare);
		$data->cItemMonth = \selling\AnalyzeLib::getProductMonths($data->e, $data->year, $data->search, $data->family);
		$data->cItemMonthBefore = \selling\AnalyzeLib::getProductMonths($data->e, $data->yearCompare, $data->search, $data->family);
		$data->cItemWeek = \selling\AnalyzeLib::getProductWeeks($data->e, $data->year, $data->search, $data->family);
		$data->cItemWeekBefore = \selling\AnalyzeLib::getProductWeeks($data->e, $data->yearCompare, $data->search, $data->family);

		$data->cItemVolume = \selling\AnalyzeLib::getVolumes($data->cItemMonth->setColumn('unit', $data->eUnit));
		$data->cItemVolumeCompare = \selling\AnalyzeLib::getVolumes($data->cItemMonthBefore->setColumn('unit', $data->eUnit));

		$data->cItemVariant = $data->family ?
			\selling\AnalyzeLib::getProductVariants($data->e, $data->year, $data->search) :
			new Collection();

		throw new ViewAction($data);

	});
?>
