<?php
new AdaptativeView('/ferme/{id}/abonnements', function($data, StructureTemplate $t) {

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$ui = new \pass\OfferUi();

	// « Reste dû » d'une date est une page à elle, qui ramène à celle de la date
	if($data->tab === 'passes' and $data->owedDate !== NULL) {

		$t->title = s("Reste dû le {value}", \pass\PassUi::getDate($data->owedDate));
		$t->canonical = \pass\OfferUi::urlOwed($data->eStructure, $data->owedDate);
		$t->mainTitle = \pass\OfferUi::getOwedDateTitle($data->eStructure, $data->owedDate);

		echo '<div class="pass-search-scope">'.$ui->getOwedDate($data->owed, $data->owedDate, $data->search->get('search')).'</div>';

		return;

	}

	$t->title = s("Abonnements {value}", \entry\IntentionUi::of($data->eStructure['name'], lower: FALSE));
	$t->canonical = \structure\StructureUi::urlSellingPasses($data->eStructure);

	// « Nouvelle offre » ajoute à la liste des offres. Sans offre, c'est le geste de l'accueil de la console, et la tête ne le
	// redouble pas
	$t->mainTitle = \pass\OfferUi::getConsoleTitle($data->eStructure, $data->tab === 'offers' and $data->canCreate and $data->saleLock === NULL and $data->cOffer->notEmpty());

	if($data->withTabs) {
		echo \pass\OfferUi::getTabs($data->eStructure, $data->tab, $data->late, $data->passes, $data->offers);
	}

	switch($data->tab) {

		case 'deliveries' :
			echo $ui->getDates($data->eStructure, $data->dates, $data->closedDates, $data->summaries, $data->turnovers, $data->states, $data->datesWrite, $data->datesDue, $data->datesUndo);
			break;

		case 'passes' :

			echo $ui->getFilters($data->eStructure, $data->search, $data->cPass->count(), $data->owed, $data->cPassRenew, $data->cPassOverpaid, $data->cPassDebit);
			echo $ui->getOmnibox($data->eStructure, $data->search, $data->dues, $data->cOfferSearch, $data->cPassSearch->count());
			echo $ui->getFound($data->search, $data->cPassSearch, $data->owed);

			break;

		case 'offers' :
			echo $ui->getOffers($data->eStructure, $data->cOffer, $data->ccPass, $data->cOfferArchived, $data->cShop, $data->canCreate, $data->saleLock);
			break;

	}

});

// La page des abonnements d'une structure qui n'en a aucun et ne peut pas encore en proposer
new AdaptativeView('arrival', function($data, StructureTemplate $t) {

	$t->title = s("Abonnements {value}", \entry\IntentionUi::of($data->eStructure['name'], lower: FALSE));
	$t->canonical = \structure\StructureUi::urlSellingPasses($data->eStructure);

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \pass\OfferUi::getArrivalTitle($data->eStructure);

	echo new \pass\OfferUi()->getArrival($data->eStructure, new \product\Product(), $data->featureOffer, $data->saleLock);

});

new AdaptativeView('/ferme/{id}/abonnements/offre/{offer}', function($data, StructureTemplate $t) {

	$t->title = $data->eOffer['name'];
	$t->canonical = \pass\OfferUi::url($data->eOffer);

	$t->nav = 'selling';
	$t->subNav = 'pass';

	$t->mainTitle = \pass\OfferUi::getOfferTitle($data->eOffer);

	echo new \pass\OfferUi()->getOffer($data->eOffer, $data->cPass, $data->cPassEnded, $data->cShop, $data->saleLock);

});
?>
