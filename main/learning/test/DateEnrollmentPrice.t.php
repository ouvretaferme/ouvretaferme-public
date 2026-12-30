<?php
namespace learning;

/**
 * Le montant d'une inscription que redisent l'écran qui suit l'envoi et les e-mails : celui du
 * statut que la personne a choisi (`DateEnrollment::getPriceChosen()`), et ce qu'elle réglera avec
 * l'organisme hors de Ouvretaferme (`DateEnrollment::getPriceOffline()`), qui ne se dit que sans
 * paiement en ligne, pour une personne que VIVEA ne finance pas, et sur un montant non nul
 * (remarques du 05/11).
 *
 * Les dates et les inscriptions sont construites en mémoire : aucune lecture ni écriture en base.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentPrice
 */
class DateEnrollmentPriceTest extends \Test {

	/**
	 * Une personne non finançable sur une date payante sans paiement en ligne règle l'autre public
	 * avec l'organisme ; la même date dit « Gratuit » à une personne finançable, sans règlement.
	 */
	public function testOffline(): void {

		$eDate = $this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0);

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC);

		$this->assertEquals(30.0, $eDateEnrollment->getPriceChosen(), 'autre public : le prix de l\'autre public');
		$this->assertEquals(30.0, $eDateEnrollment->getPriceOffline(), 'autre public : réglé avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::FARMER);

		$this->assertEquals(0.0, $eDateEnrollment->getPriceChosen(), 'finançable : le prix du public financé');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'finançable : rien à régler');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NETWORK, priceFunded: 42.0, price: 210.0), DateEnrollment::FARMER);

		$this->assertEquals(42.0, $eDateEnrollment->getPriceChosen(), 'finançable sur une date à deux montants payants : le public financé');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'finançable : jamais de règlement dit, même sur un montant dû');

	}

	/**
	 * Une inscription faite au nom d'une structure dont l'abonnement a été reconnu (`subscribedAt`)
	 * redit le prix abonné de la date, ou « Autre public » quand le réseau l'a vidé depuis (R1), et
	 * règle ce montant avec l'organisme quand il n'est pas nul. Le prix posé par l'équipe passe avant,
	 * puis le statut VIVEA.
	 */
	public function testSubscription(): void {

		$subscribedAt = '2026-11-14';

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 150.0, priceSubscribed: 0.0), DateEnrollment::PUBLIC, subscribedAt: $subscribedAt);

		$this->assertEquals(0.0, $eDateEnrollment->getPriceChosen(), 'prix abonné à 0, autre public : 0');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'à 0 : rien à régler avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: NULL, price: 150.0, priceSubscribed: 30.0), NULL, subscribedAt: $subscribedAt);

		$this->assertEquals(30.0, $eDateEnrollment->getPriceChosen(), 'prix abonné à 30, sans statut : 30');
		$this->assertEquals(30.0, $eDateEnrollment->getPriceOffline(), 'et se règle avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: NULL, price: 150.0), DateEnrollment::PUBLIC, subscribedAt: $subscribedAt);

		$this->assertEquals(150.0, $eDateEnrollment->getPriceChosen(), 'prix abonné vidé depuis : « Autre public »');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NETWORK, priceFunded: 42.0, price: 210.0, priceSubscribed: 0.0), DateEnrollment::FARMER, subscribedAt: $subscribedAt);

		$this->assertEquals(42.0, $eDateEnrollment->getPriceChosen(), 'finançable : VIVEA passe avant l\'abonnement');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 150.0, priceSubscribed: 0.0), DateEnrollment::PUBLIC, price: 12.0, priceCustom: TRUE, subscribedAt: $subscribedAt);

		$this->assertEquals(12.0, $eDateEnrollment->getPriceChosen(), 'le prix de l\'équipe passe avant tout');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'et ne se règle pas avec l\'organisme : la place le paie en ligne');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::TRAINEE, priceFunded: 0.0, price: 150.0, priceSubscribed: 0.0), DateEnrollment::PUBLIC, price: 0.0, subscribedAt: $subscribedAt);

		$this->assertEquals(0.0, $eDateEnrollment->getPriceChosen(), 'paiement en ligne, prix abonné à 0 : 0');

	}

	/**
	 * Le paiement en ligne encaisse déjà le montant : aucun règlement avec l'organisme, quel que soit
	 * le statut.
	 */
	public function testOnline(): void {

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::TRAINEE, priceFunded: 0.0, price: 30.0), DateEnrollment::PUBLIC, price: 30.0);

		$this->assertEquals(30.0, $eDateEnrollment->getPriceChosen(), 'paiement en ligne : le prix de l\'autre public');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'paiement en ligne : rien à régler avec l\'organisme');

	}

	/**
	 * Une personne partie payer n'empêche pas la date de cesser de faire payer
	 * (`DateEnrollmentLib::existsPricedByDate()`) : sa place garde son prix et son paiement en ligne, et
	 * rien ne lui dit de régler une seconde fois avec l'organisme, avant comme après son paiement. La
	 * place voisine, sans prix à elle, règle avec l'organisme.
	 */
	public function testPaidOnlineAfterOfferChanged(): void {

		$eDate = $this->getDate(Date::NETWORK, priceFunded: 0.0, price: 30.0);

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, status: DateEnrollment::CONFIRMED);

		$this->assertEquals(30.0, $eDateEnrollment->getPriceOffline(), 'sans prix à elle, la place voisine règle avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::PAYING);

		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'partie payer : rien à régler avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::CONFIRMED, paidAt: '2026-11-03 10:00:00');

		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'payée : rien à régler avec l\'organisme');

	}

	/**
	 * Le prix redit après l'envoi : le public financé à 0 € avec un financeur nommé se dit « Financé »,
	 * avec sa réserve, que la personne se soit dite finançable ou qu'elle ne sache pas. « Gratuit »
	 * reste pour une date sans financeur ou gratuite pour tous, pour le prix abonné à 0, et pour un prix
	 * que l'équipe a mis à 0.
	 */
	public function testAmount(): void {

		$vivea = new \Set(Course::VIVEA);

		$amounts = fn(DateEnrollment $eDateEnrollment) => CourseUi::getChosenAmount($eDateEnrollment, $eDateEnrollment->getPriceChosen());

		$eDate = $this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0, funding: $vivea);

		$this->assertEquals([s("Financé"), s("Sous réserve d'éligibilité")], $amounts($this->getDateEnrollment($eDate, DateEnrollment::FARMER)), 'finançable : la réserve suit');
		$this->assertEquals([\util\TextUi::money(30.0), ''], $amounts($this->getDateEnrollment($eDate, DateEnrollment::PUBLIC)), 'autre public : le montant');
		$this->assertEquals([s("Gratuit"), ''], $amounts($this->getDateEnrollment($eDate, DateEnrollment::FARMER, price: 0.0, priceCustom: TRUE)), 'mis à 0 par l\'équipe : sans réserve');
		$this->assertEquals([s("Gratuit"), ''], $amounts($this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0), DateEnrollment::FARMER)), 'aucun financeur nommé');
		$this->assertEquals([s("Gratuit"), ''], $amounts($this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 0.0, funding: $vivea), DateEnrollment::FARMER)), 'gratuite pour tous');
		$this->assertEquals([s("Gratuit"), ''], $amounts($this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0, priceSubscribed: 0.0, funding: $vivea), DateEnrollment::PUBLIC, subscribedAt: '2026-11-14')), 'prix abonné à 0');
		$this->assertEquals([s("Gratuit"), ''], $amounts($this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: NULL, price: 0.0, funding: $vivea), DateEnrollment::FARMER)), 'sans prix du public financé');
		$this->assertEquals([\util\TextUi::money(42.0), ''], $amounts($this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 42.0, price: 210.0, funding: $vivea), DateEnrollment::FARMER)), 'un public financé payant : son montant');

	}

	/**
	 * Une date que VIVEA ne finance pas ne demande aucun statut : avec deux montants, rien ne dit
	 * lequel vaut, et l'e-mail garde les deux ; avec un seul, c'est celui de tous. Le prix posé par
	 * l'équipe l'emporte sur le statut.
	 */
	public function testWithoutStatus(): void {

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0), NULL);

		$this->assertEquals(NULL, $eDateEnrollment->getPriceChosen(), 'deux montants sans statut : aucun');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'deux montants sans statut : rien à dire');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: NULL, price: 30.0), NULL);

		$this->assertEquals(30.0, $eDateEnrollment->getPriceChosen(), 'un seul montant : celui de tous');
		$this->assertEquals(30.0, $eDateEnrollment->getPriceOffline(), 'un seul montant : réglé avec l\'organisme');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::NONE, priceFunded: 0.0, price: 30.0), DateEnrollment::PUBLIC, price: 12.0, priceCustom: TRUE);

		$this->assertEquals(12.0, $eDateEnrollment->getPriceChosen(), 'prix de l\'équipe');
		$this->assertEquals(NULL, $eDateEnrollment->getPriceOffline(), 'prix de l\'équipe, payé en ligne par la place');

	}

	/**
	 * Une place annulée ne doit rien, ni sur sa fiche ni dans la liste du bureau (`isOwing()`), qu'elle
	 * ait payé ou non ; le paiement reçu reste lu (`isPaid()`). Une place en liste d'attente ne doit
	 * rien non plus. Une place confirmée qui n'a pas payé doit son prix (arbitrages du 10/11).
	 */
	public function testCanceledOwesNothing(): void {

		$eDate = $this->getDate(Date::TRAINEE, priceFunded: 0.0, price: 30.0);

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::CONFIRMED);

		$this->assertTrue($eDateEnrollment->isOwing(), 'confirmée sans paiement : doit son prix');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::CANCELED);

		$this->assertTrue($eDateEnrollment->isDue(), 'annulée sans paiement : le prix reste posé et non payé');
		$this->assertFalse($eDateEnrollment->isOwing(), 'annulée sans paiement : ne doit rien');
		$this->assertFalse($eDateEnrollment->isPaid(), 'annulée sans paiement : aucun paiement');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::CANCELED, paidAt: '2026-11-03 10:00:00');

		$this->assertFalse($eDateEnrollment->isOwing(), 'annulée payée : ne doit rien');
		$this->assertTrue($eDateEnrollment->isPaid(), 'annulée payée : le paiement reçu se lit toujours');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::WAITING);

		$this->assertTrue($eDateEnrollment->isDue(), 'en liste d\'attente sans paiement : le prix reste posé et non payé');
		$this->assertFalse($eDateEnrollment->isOwing(), 'en liste d\'attente sans paiement : ne doit rien');

	}

	/**
	 * Seule une place tenue paie (`isTaken()`), demandée ou confirmée : une place en liste d'attente ne
	 * paie pas tant qu'on ne lui donne pas de place (décidé le 2026-11-10), payée ou non. `isOwing()` lit
	 * la même liste, plus la ligne partie payer, c'est elle que relit sous verrou la garde du lien de
	 * paiement (`payment\DateEnrollmentSaleLib::getPaymentUrl()`).
	 */
	public function testWaitingDoesNotPay(): void {

		$this->setClock('2026-11-10 10:00:00');

		$eDate = $this->getDate(Date::TRAINEE, priceFunded: 0.0, price: 30.0, endAt: '2026-12-01 17:00:00');

		foreach([DateEnrollment::REQUESTED, DateEnrollment::CONFIRMED] as $status) {

			$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: $status);

			$this->assertTrue($eDateEnrollment->isTaken(), $status.' : tient sa place');
			$this->assertTrue($eDateEnrollment->acceptPay(), $status.' due : se paie');
			$this->assertTrue($eDateEnrollment->isOwing(), $status.' due : doit son prix');

		}

		foreach([DateEnrollment::WAITING, DateEnrollment::CANCELED, DateEnrollment::PAYING] as $status) {

			$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: $status);

			$this->assertFalse($eDateEnrollment->isTaken(), $status.' : ne tient pas de place');
			$this->assertFalse($eDateEnrollment->acceptPay(), $status.' due : ne se paie pas par sa page');

		}

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::PAYING);

		$this->assertTrue($eDateEnrollment->isOwing(), 'partie payer : doit son prix, son lien se crée');

		$eDateEnrollment = $this->getDateEnrollment($eDate, DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::WAITING, paidAt: '2026-11-03 10:00:00');

		$this->assertFalse($eDateEnrollment->acceptPay(), 'en attente payée : ne se paie pas');
		$this->assertTrue($eDateEnrollment->isPaid(), 'en attente payée : le paiement reçu se lit');

		$eDateEnrollment = $this->getDateEnrollment($this->getDate(Date::TRAINEE, priceFunded: 0.0, price: 30.0, endAt: '2026-11-09 17:00:00'), DateEnrollment::PUBLIC, price: 30.0, status: DateEnrollment::CONFIRMED);

		$this->assertFalse($eDateEnrollment->acceptPay(), 'confirmée due sur une date passée : ne se paie plus');

	}

	/**
	 * Le prix de la date vide, celui de sa formation, comme `Date::getPrice()` le lit.
	 */
	private function getDate(string $offer, ?float $priceFunded, ?float $price, ?string $endAt = NULL, ?float $priceSubscribed = NULL, ?\Set $funding = NULL): Date {

		return new Date([
			'offer' => $offer,
			'endAt' => $endAt,
			'priceCustom' => FALSE,
			'priceFunded' => NULL,
			'price' => NULL,
			'funding' => NULL,
			'course' => new Course(['priceFunded' => $priceFunded, 'price' => $price, 'priceSubscribed' => $priceSubscribed, 'funding' => $funding, 'community' => new \structure\Structure(), 'type' => Course::ONSITE, 'checks' => new \Set(0)]),
		]);

	}

	private function getDateEnrollment(Date $eDate, ?string $vivea, ?float $price = NULL, bool $priceCustom = FALSE, ?string $status = NULL, ?string $paidAt = NULL, ?string $subscribedAt = NULL): DateEnrollment {

		return new DateEnrollment([
			'date' => $eDate,
			'vivea' => $vivea,
			'status' => $status,
			'price' => $price,
			'priceCustom' => $priceCustom,
			'paidAt' => $paidAt,
			'subscribedAt' => $subscribedAt,
		]);

	}

}
