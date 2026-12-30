<?php
/**
 * La feuille de distribution, ouverte par deux portes : le bureau depuis un jour de son calendrier
 * ou une ligne de ses dates (`canManage()` sur l'AMAP), avec tous les producteurs de la date, et le producteur dans
 * le pli d'une date qu'il tient (`canSelling()` sur sa ferme), avec ses seuls rangs.
 *
 * L'origine voyage du lien jusqu'au POST (`amap` ou `producer`), et c'est elle qui dit sur quelle
 * structure les droits se lisent : la structure de l'adresse est l'AMAP pour le bureau, la ferme pour
 * le producteur. Les gestes d'écriture passent la paire `canWrite`, `acceptWrite` de `write()`, qui
 * ferme les structures école, puis le droit propre au geste (`$gestures`), que l'écran lit aussi pour
 * ne proposer que ce que l'action acceptera.
 */
/**
 * La date et les producteurs qu'elle montre, lus sans droit : le document PDF passe par ici depuis la
 * route distante, sans connecté. Une date que le bureau ne tient pas, ou que le producteur ne livre
 * pas, rend 404, passée comme à venir : la feuille sert aussi à rattraper un émargement.
 */
$load = function($data, string $origin, ?int $producerId, ?int $distributionId): void {

	$data->eStructure = $data->e;
	$data->origin = $origin;

	$data->eDistribution = \amap\DistributionLib::getById($distributionId)->validate();

	// L'AMAP se pose sur la date avec son nom, que la tête du document imprime au-dessus de chaque bloc.

	if($origin === 'amap') {

		$data->eDistribution->validateProperty('amap', $data->eStructure);
		$data->eDistribution['amap'] = $data->eStructure;

		$data->eProducer = new \amap\Producer();
		$data->cProducer = \amap\SheetLib::getProducers($data->eStructure, $data->eDistribution);

	} else {

		$data->eProducer = \amap\ProducerLib::getMemorizedByProducer($data->eStructure)->get($producerId, new \amap\Producer())->validate();

		if(in_array($data->eDistribution['id'], \amap\DistributionHolderLib::getDistributionIdsByProducer($data->eProducer, [\amap\DistributionHolder::ACTIVE]), TRUE) === FALSE) {
			throw new NotExistsAction('amap\Distribution #'.$data->eDistribution['id']);
		}

		$data->eDistribution['amap'] = $data->eProducer['amap'];
		$data->cProducer = new Collection([$data->eProducer['id'] => $data->eProducer]);

	}

};

/**
 * Le document du bureau borné à un producteur de la date. Il se cherche parmi ceux que `$load` a lus :
 * un producteur d'un autre collectif, ou qui ne tient pas cette date, rend 404. Sans producteur
 * demandé le document reste entier, et chez le producteur, qui n'imprime que sa feuille, rien ne se
 * choisit.
 *
 * Une route qui lit un droit la joue après `$authorize` : jouée avant, elle répondrait 404 ou 403
 * selon le producteur demandé, et dirait à un membre qui n'est pas du bureau qui tient la date.
 */
$selectProducer = function($data, ?int $producerSelectedId): void {

	$data->eProducerSelected = new \amap\Producer();

	if($data->origin !== 'amap' or $producerSelectedId === NULL) {
		return;
	}

	$data->eProducerSelected = $data->cProducer->get($producerSelectedId, new \amap\Producer())->validate();
	$data->cProducer = new Collection([$data->eProducerSelected['id'] => $data->eProducerSelected]);

};

/**
 * Le document à fabriquer. La feuille d'émargement (`signing`) est celle du bureau seul, qui réunit
 * les adhérents de tous les producteurs de la date : chez le producteur le paramètre n'est pas lu, il
 * reçoit sa feuille. Elle ne se borne à aucun producteur.
 */
$selectDocument = function($data) use($selectProducer): void {

	$data->signing = ($data->origin === 'amap' and GET('signing', 'bool'));

	$selectProducer($data, $data->signing ? NULL : GET('producerSelected', '?int'));

};

/**
 * Le droit d'ouvrir la feuille, et ce que l'écran propose. Le bureau émarge, crédite une cagnotte et
 * pointe un règlement du jour sur la vente du producteur ; le producteur émarge avec le droit de
 * vendre, et ne règle une vente qu'avec le droit d'écrire les ventes. Le crédit d'une cagnotte se
 * décide en plus sur le producteur du rang (`Producer::canCredit()`), comme sur son onglet
 * Règlements et sur la page du bureau.
 */
$authorize = function($data): void {

	if($data->origin === 'amap') {

		$data->eStructure->validate('canManage', 'isAmap');

		$write = $data->eStructure->acceptWrite();

		$data->gestures = [
			'collect' => $write,
			'credit' => $write,
			'pay' => $write
		];

	} else {

		$data->eStructure->validate('canSelling');

		$write = $data->eStructure->acceptWrite();

		$data->gestures = [
			'collect' => $write,
			'credit' => $write,
			'pay' => ($write and $data->eStructure->canWriteSelling())
		];

	}

};

/**
 * Le rang qu'un geste touche, relu par la même lecture que la page, dans le bloc de son producteur :
 * un rang que le bureau ne voit pas chez ce producteur, ou que le producteur ne sert pas ce jour-là,
 * rend 404. Le geste n'est accepté que si l'écran le proposait.
 *
 * Lu en GET comme en POST : le panneau de « Créditer » s'ouvre sur le rang qu'il redessinera.
 */
$readRow = function($data, string $gesture) use($load, $authorize): void {

	$origin = (INPUT('origin') === 'producer') ? 'producer' : 'amap';

	$load($data, $origin, INPUT('producer', '?int'), INPUT('distribution', '?int'));
	$authorize($data);

	if($data->gestures[$gesture] === FALSE) {
		throw new NotAllowedAction();
	}

	$data->eProducerRow = $data->cProducer->get(INPUT('producer', '?int'), new \amap\Producer())->validate();
	$data->success = NULL;
	$data->panel = NULL;
	$data->paid = NULL;
	$data->eSubscription = \amap\SheetLib::getRow($data->eDistribution, $data->eProducerRow, INPUT('subscription', 'int'), payments: $gesture !== 'collect')->validate();

};

/** La personne du rang et son point, relus après un émargement sur toute la feuille, dont les comptes changent aussi. */
$readPickup = function($data): void {

	\amap\SheetLib::fillCollect($data->eDistribution, $data->cProducer);

	[$data->ePoint, $data->cSubscriptionPickup] = \amap\SheetLib::getPickup($data->eDistribution, $data->eSubscription['id']);

};

/** Les rangs de la fiche chez ce producteur, relus après un règlement : ils partagent sa vente ou sa cagnotte. */
$readCustomerRows = function($data): void {

	$data->cSubscriptionChanged = \amap\SheetLib::getRows(
		$data->eDistribution,
		$data->eProducerRow,
		$data->eProducerRow['cSubscription']->find(fn(\amap\Subscription $eSubscription) => $eSubscription['customerProducer']->is($data->eSubscription['customerProducer']))->getIds()
	);

};

new \structure\StructurePage()
	->applyElement(fn($data, \structure\Structure $e) => \structure\StructureLib::connectDatabase($e, migrate: $e->canRead()))
	->read('/ferme/{id}/distributions/{distribution@int}/feuille', function($data) use($load, $authorize) {

		$load($data, 'amap', NULL, GET('distribution', '?int'));
		$authorize($data);

		\amap\SheetLib::fill($data->eDistribution, $data->cProducer, $data->origin);
		\amap\DistributionHolderLib::fillDistributions($data->eStructure, new Collection([$data->eDistribution['id'] => $data->eDistribution]));

		$data->help = \amap\StartLib::hasHelp($data->eStructure);

		// La roue annule la date, ou la supprime quand elle est vide, et le bloc d'une date annulée rétablit, comme
		// les disques de la date dépliée sur la page des distributions : un contrat archivé qui livre la date les ferme, et l'annulation choisit
		// entre sa confirmation et son panneau sur les souscriptions engagées, les commandes de la boutique
		// et les permanences retirées.
		$cDistribution = new Collection([$data->eDistribution['id'] => $data->eDistribution]);

		\amap\BalanceLib::fillArchivedByDistributions($cDistribution);
		\amap\DistributionLib::fillEmpty($cDistribution);

		if($data->eDistribution->assertRemove()) {
			\amap\SubscriptionDistributionLib::fillEngagedByDistributions($cDistribution);
			\amap\DutyLib::fillWithdrawn($data->eDistribution);
			\amap\DistributionLib::fillOrders($cDistribution);
		}

		// Ceux dont le bureau peut imprimer la feuille seule : un producteur qui ne sert personne n'a pas
		// de page dans le document, et la sienne ne dirait que cela.
		$data->cProducerServing = $data->cProducer->find(fn(\amap\Producer $eProducer) => $eProducer['cSubscription']->notEmpty(), clone: FALSE);

		throw new DynamicAction($data, ':get');

	}, validate: ['canRead'])
	->read('/ferme/{id}/amap/{amap}/distributions/{distribution@int}/feuille', function($data) use($load, $authorize) {

		// La route exige `canSelling`, le droit que `$authorize` demande au producteur, et le joue avant
		// la porte et `$load` : un membre sans ce droit reçoit le même refus pour tout rattachement
		// nommé, retiré ou non, et n'apprend rien de ceux de la ferme.
		\amap\ProducerLib::validateSpace($data->e, GET('amap', '?int'));

		$load($data, 'producer', GET('amap', '?int'), GET('distribution', '?int'));
		$authorize($data);

		\amap\SheetLib::fill($data->eDistribution, $data->cProducer, $data->origin);

		$data->help = \amap\StartLib::hasHelp($data->eProducer['amap']);
		$data->cProducerServing = new Collection();

		throw new DynamicAction($data, ':get');

	}, validate: ['canSelling'])
	/**
	 * Le document, fabriqué comme l'engagement (`page/subscription.p.php`) : Puppeteer lit la route
	 * distante, qui rend le HTML par la même lecture que l'écran.
	 */
	->read('pdf', function($data) use($load, $authorize, $selectDocument) {

		$producerId = GET('producer', '?int');

		$load($data, ($producerId === NULL) ? 'amap' : 'producer', $producerId, GET('distribution', '?int'));
		$authorize($data);
		$selectDocument($data);

		\amap\DistributionLib::fillWithYear(new Collection([$data->eDistribution['id'] => $data->eDistribution]));

		$url = '/amap/sheet:getPdf?id='.$data->eStructure['id'].'&distribution='.$data->eDistribution['id'].($producerId === NULL ? '' : '&producer='.$producerId);

		// La signature ouvre sans droit tout ce que l'adresse nomme : le producteur choisi et la feuille
		// d'émargement y entrent par ce que la page a relu, jamais par la valeur reçue.
		if($data->eProducerSelected->notEmpty()) {
			$url .= '&producerSelected='.$data->eProducerSelected['id'];
		}

		if($data->signing) {
			$url .= '&signing=1';
		}

		$filename = \amap\SheetUi::getPdfFilename($data->eDistribution, $data->eProducerSelected, $data->signing);
		$content = \selling\PdfLib::build($url, $filename, footer: \main\PdfUi::getPagingFooter());

		if($content === NULL) {
			throw new NotExistsAction();
		}

		throw new PdfAction($content, $filename);

	}, validate: ['canRead'])
	// Clé distante `selling`, celle que `PdfLib::build()` signe. Aucun droit ne se lit ici, faute de
	// connecté : l'action `pdf` les a lus avant de faire signer l'adresse.
	->remote('getPdf', 'selling', function($data) use($load, $selectDocument) {

		$producerId = GET('producer', '?int');

		$load($data, ($producerId === NULL) ? 'amap' : 'producer', $producerId, GET('distribution', '?int'));
		$selectDocument($data);

		\amap\SheetLib::fill($data->eDistribution, $data->cProducer, $data->origin);

		// La charte des documents imprime la raison sociale d'une structure, à défaut son nom, en tête et
		// en pied (`\main\PdfUi::getStructure()`, `getFooter()`) : la page d'un producteur ne titre son
		// nom d'usage, celui du récapitulatif et du fichier, que si elle en imprime un autre. La casse ne
		// fait pas un autre nom, la tête s'imprimant en capitales.
		foreach($data->cProducer as $eProducer) {
			$eProducer['legalNameDistinct'] = ($eProducer['producer']['legalName'] !== NULL and mb_strtolower($eProducer['producer']['legalName']) !== mb_strtolower($eProducer['producer']['name']));
		}

		throw new ViewAction($data);

	})
	// `all` émarge tout ce qui reste à la personne du rang, chez les seuls producteurs que la feuille montre. Sans
	// lui, le rang émarge ce qui lui reste : un panier avancé à une date déjà émargée s'ajoute à celui déjà pris.
	->write('doCollect', function($data) use($readRow, $readPickup) {

		$readRow($data, 'collect');

		if(POST('all', 'bool')) {
			\amap\SheetLib::fillCollect($data->eDistribution, $data->cProducer);
			$cSubscriptionDistribution = \amap\SheetLib::getCollectable($data->eDistribution, $data->eSubscription['id']);
		} else {
			$cSubscriptionDistribution = $data->eSubscription['cSubscriptionDistributionServed']->find(fn(\amap\SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution->acceptCollect());
		}

		// Plus rien à émarger : le refus se lit sur le rang entier.
		\amap\SubscriptionDistributionLib::collect($cSubscriptionDistribution->notEmpty() ? $cSubscriptionDistribution : $data->eSubscription['cSubscriptionDistributionServed']);

		$readPickup($data);

		throw new ViewAction($data, ':doCollect');

	})
	->write('doCollectCancel', function($data) use($readRow, $readPickup) {

		$readRow($data, 'collect');

		\amap\SubscriptionDistributionLib::collectCancel($data->eSubscription['cSubscriptionDistributionServed']);

		$readPickup($data);

		throw new ViewAction($data, ':doCollect');

	})
	/**
	 * « Créditer » sur la feuille : le panneau de la page du bureau et de l'onglet Règlements
	 * (`page/wallet.p.php`), sur la cagnotte de la fiche du rang, avec les mêmes refus. Le panneau
	 * poste à la feuille, qui redessine tous les rangs de la fiche chez ce producteur : ils lisent la
	 * même cagnotte.
	 */
	->read('credit', function($data) use($readRow) {

		$readRow($data, 'credit');

		$data->eProducerRow->validate('canCredit', 'acceptCredit');

		$data->eCustomer = \amap\WalletLib::getForCredit($data->eProducerRow, $data->eSubscription['customerProducer']['id'])->validate();
		$data->eWallet = \amap\WalletLib::prepareCredit($data->eProducerRow, $data->eCustomer);

		throw new ViewAction($data);

	}, validate: ['canRead'])
	->write('doCredit', function($data) use($readRow, $readCustomerRows) {

		$readRow($data, 'credit');

		$data->eProducerRow->validate('canCredit', 'acceptCredit');

		$eCustomer = \amap\WalletLib::getForCredit($data->eProducerRow, $data->eSubscription['customerProducer']['id'])->validate();

		\amap\WalletLib::credit($data->eProducerRow, $eCustomer, $_POST);

		$readCustomerRows($data);

		$data->panel = '#panel-amap-wallet-credit';
		$data->success = ['Producer::credited'];

		throw new ViewAction($data, ':doRows');

	})
	/**
	 * Le règlement du jour et ce qui reste dû des distributions passées, réglés en une fois par le
	 * moyen choisi (`SaleLib::payByPayer()`). Une vente réunit les contrats d'un même adhérent chez ce
	 * producteur : tous ses rangs du bloc se redessinent, et celui du geste dit ce qu'il a reçu, avec la
	 * clé qui l'annule.
	 */
	->write('doPay', function($data) use($readRow, $readCustomerRows) {

		$readRow($data, 'pay');

		[$cPayment, $eMethod] = \amap\SaleLib::payByPayer($data->eProducerRow, $data->eSubscription, $_POST);

		$data->paid = [
			'cPayment' => $cPayment,
			'key' => \amap\SaleLib::getPayKey($data->eSubscription, $cPayment)
		];

		$readCustomerRows($data);

		$eCustomer = $data->eSubscription['eCustomerHolder']->empty() ? $data->eSubscription['cCustomerPickup']->first() : $data->eSubscription['eCustomerHolder'];

		$data->success = ['SubscriptionDistribution::paid', [
			'eCustomer' => $data->eSubscription->getCustomerNamed(($data->origin === 'producer') ? \amap\Contract::PRODUCER : \amap\Contract::AMAP, $eCustomer),
			'amount' => $cPayment->sum('amountIncludingVat'),
			'eMethod' => $eMethod
		]];

		throw new ViewAction($data, ':doRows');

	})
	/** Le règlement que ce rang vient de recevoir, repris par la clé de sa réponse : aucun autre ne s'annule d'ici. */
	->write('doPayCancel', function($data) use($readRow, $readCustomerRows) {

		$readRow($data, 'pay');

		$fw = new FailWatch();

		$cPayment = \amap\SaleLib::cancelPay($data->eProducerRow, $data->eSubscription, POST('key'));

		$fw->validate();

		$readCustomerRows($data);

		$data->success = ['SubscriptionDistribution::payCanceled', ['amount' => $cPayment->sum('amountIncludingVat')]];

		throw new ViewAction($data, ':doRows');

	});
?>
