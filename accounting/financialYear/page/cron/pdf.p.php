<?php
new Page()
	->cron('clean', function($data) {

		$cStructure = \structure\Feature::model()
			->select(['structure' => \structure\Structure::getSelection()])
			->whereHasFinancialYears(TRUE)
			->getCollection()
			->getColumnCollection('structure');

		foreach($cStructure as $eStructure) {

			\structure\StructureLib::runInPass($eStructure, 'financialYear/cron/pdf', fn(\structure\Structure $eStructure) => \financialYear\DocumentLib::clean());

		}

	}, interval: '0 5 * * *');
?>
