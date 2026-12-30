<?php
/**
 * La page où le prestataire ramène après un paiement, désignée par la référence signée de son lien
 * (`LinkLib::getByPublicReference()`), qui en est le seul secret. Un lien qui n'est pas payé n'y montre que son état,
 * jamais ce qu'il règle, son montant ni la structure (`LinkUi::getUnpaid()`) ; une place de formation a son écran.
 */

// La référence signée ouvre la page à qui la tient, sans expirer : le journal des erreurs ne la garde pas
\dev\ErrorPhpLib::hideParameter('id');

$start = function($data) {

	$data->eLink = \payment\LinkLib::getByPublicReference(GET('id', '?string', NULL))->validate();

	// Les adresses de la page et de l'état du paiement, construites depuis le lien : la page qui attend l'avis du
	// prestataire interroge l'état, qui la ramène sur la page une fois l'attente finie
	$reference = urlencode(\payment\LinkLib::getPublicReference($data->eLink));

	$data->eLink['urlPublic'] = '/paiement?id='.$reference;
	$data->eLink['urlStatus'] = '/paiement:status?id='.$reference;

};

new Page($start)
	->get('/paiement', function($data) {

		$data->eDateEnrollmentSale = ($data->eLink['source'] === \payment\Link::SALE)
			? \payment\DateEnrollmentSaleLib::getForPublic($data->eLink['sale'])
			: new \payment\DateEnrollmentSale();

		$data->eCommunity = new \structure\Community();

		if($data->eDateEnrollmentSale->notEmpty()) {

			$eDateEnrollment = $data->eDateEnrollmentSale['dateEnrollment'];

			// Le réseau de la formation, dont la page rappelle les formations, et que la vente ne désigne pas quand
			// un autre la vend (`DateEnrollmentSaleLib::getSeller()`)
			$data->eCommunity = \structure\StructureLib::getById($eDateEnrollment['date']['course']['community'])->community();

			// Ce que l'écran de retour d'une place dit de la suite, une fois l'avis de paiement reçu : le rappel
			// d'avant la date, et le compte à l'adresse d'une ligne sans accusé, où se connecter pour la voir
			if($data->eLink['status'] === \payment\Link::PAID) {

				$eDateEnrollment['remindAhead'] = \learning\DateEnrollmentLib::isRemindAhead($eDateEnrollment);

				// Le niveau de départ, demandé au seul navigateur qui a pris la place : la référence du paiement
				// suffit à lire cette page, et peut se transmettre
				$eDateEnrollment['levelAsked'] = (
					\learning\DateEnrollmentLib::getWritten($eDateEnrollment['date'])->is($eDateEnrollment) and
					\learning\DateEnrollmentLib::isLevelMissing($eDateEnrollment)
				);

				if($eDateEnrollment['mailedAt'] === NULL) {
					\learning\DateEnrollmentLib::fillAccount($eDateEnrollment);
				}

			}

		}

		throw new ViewAction($data);

	})
	/**
	 * L'état du paiement, que la page interroge tant que l'avis du prestataire n'est pas arrivé (`PaymentLink.watch()`) :
	 * rien tant que le lien n'est pas payé, puis le retour sur la page, qui montre le paiement reçu. Elle n'écrit rien.
	 */
	->get('/paiement:status', function($data) {

		if($data->eLink->acceptPublicPending()) {
			throw new VoidAction();
		}

		throw new RedirectAction($data->eLink['urlPublic']);

	});
?>
