<?php
new \asset\RevisionPage(function($data) {

	\structure\StructureLib::load($data, accounting: TRUE);

	$data->eStructure->validate('canManageAccounting');

	$data->eAsset = \asset\AssetLib::getById(REQUEST('asset'))->validate('acceptRevise');

})
	/**
	 * Les valeurs que le serveur calcule sont posées ici, pas construites depuis le POST : la date
	 * porte au premier jour de l'exercice courant, la base est ce qui reste à amortir à cette date,
	 * valeur nette comptable moins la valeur résiduelle, et la durée d'origine est celle d'avant le
	 * premier changement de cet exercice — sans quoi corriger une saisie ferait perdre la trace de la
	 * durée initiale.
	 *
	 * RevisionLib::getPropertiesCreate() ne laisse construire que durationNew et reason : le POST ne
	 * peut donc pas les écraser.
	 */
	->getCreateElement(function($data) {

		$eFinancialYear = $data->eStructure['eFinancialYear'];

		$eRevisionExisting = \asset\RevisionLib::getByFinancialYearForAsset($data->eAsset, $eFinancialYear);

		$data->eRevision = $eRevisionExisting;

		$data->eAsset['netValueAtStart'] = \asset\RevisionLib::getNetValueAt($data->eAsset, $eFinancialYear);
		$data->eAsset['amortizableBaseAtStart'] = \asset\RevisionLib::getSegmentBaseAt($data->eAsset, $eFinancialYear);
		$data->eAsset['isFiscalKept'] = \asset\RevisionLib::isFiscalKept($data->eAsset, $eRevisionExisting);

		// Lue avant l'enregistrement, qui la réécrit sur la fiche
		$data->durationBefore = (int)$data->eAsset['economicDuration'];

		return new \asset\Revision([
			'asset' => $data->eAsset,
			'type' => \asset\Revision::DURATION,
			'date' => $eFinancialYear['startDate'],
			'financialYear' => $eFinancialYear,
			'amortizableBase' => $data->eAsset['amortizableBaseAtStart'],
			'durationOld' => \asset\RevisionLib::getDurationOld($data->eAsset, $eRevisionExisting),
		]);

	})
	->create(function($data) {

		throw new ViewAction($data);

	})
	->doCreate(function($data) {

		\securing\LogLib::createByValues(
			\securing\LogSetting::ASSET_UPDATE,
			['asset' => $data->eAsset]
		);

		// La durée d'une fiche se corrige aussi hors du panneau : elle peut différer de celle de la révision
		$durationNew = (int)$data->e['durationNew'];
		$isSameDuration = (
			$durationNew === $data->durationBefore and
			($data->eRevision->empty() or $durationNew === (int)$data->eRevision['durationNew'])
		);

		// L'élément reste sans id quand la durée saisie est celle d'avant l'exercice
		if($isSameDuration === FALSE) {
			$success = $data->e->exists() ? 'Revision::created' : 'Revision::deleted';
		} else if($data->eRevision->notEmpty() and (string)$data->e['reason'] !== (string)$data->eRevision['reason']) {
			$success = 'Revision::reason.updated';
		} else {
			$success = 'Revision::unchanged';
		}

		throw new ReloadAction('asset', $success);

	});
