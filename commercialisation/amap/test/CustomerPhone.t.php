<?php
namespace amap;

require_once __DIR__.'/MembershipDueFixture.t.php';

/**
 * La liste des adhérents et la fiche d'un adhérent, dans ce que le téléphone montre et cache.
 *
 * Ce qui s'y prouve, un bug par cas :
 * 1. glissé, un rang offre « Marquer réglée » à qui doit une cotisation dont le moyen est connu, et à lui
 *    seul : ni à qui l'a réglée, ni à qui la doit sans moyen, que la roue demande ;
 * 2. il offre l'invitation à qui a une adresse et pas de compte, et à lui seul ;
 * 3. un ancien adhérent garde au glissé le règlement de la cotisation qu'il doit, sans l'invitation, et
 *    qui ne peut pas écrire la fiche n'a aucun geste ;
 * 4. une cotisation réglée et son moyen ne s'écrivent pas au téléphone ; due, ou reçue en trop, si ;
 * 5. rien à encaisser : la tête n'a pas de chiffre, et un jeton qui ne garde personne est caché, sauf
 *    choisi, d'où il se retire ;
 * 6. une adresse écrite dans la liste montre ou cache le jeton « Sans adresse e-mail » avec son nombre ;
 * 7. la fiche porte ses gestes en disques et plus dans sa tête, et n'en a aucun sur un ancien adhérent
 *    ni pour qui ne peut pas l'écrire ;
 * 8. dans « Adhésions », seule la cotisation à régler garde son badge au téléphone.
 *
 * Témoins : au bureau, la roue garde les mêmes gestes ; chaque absence se lit à côté d'un rang qui a le geste.
 *
 * Lancement : dev/test package=amap file=CustomerPhone
 */
class CustomerPhoneTest extends MembershipDueFixtureTest {

	public function testASwipedRowMarksPaidOnlyADueFeeWithAKnownMethod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK, \payment\MethodLib::CASH]);
		$eMethod = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$eMembershipKnown = $this->member($eStructure, 'Anouk', $eMethod);
		$eMembershipUnknown = $this->member($eStructure, 'Basile');
		$eMembershipPaid = $this->member($eStructure, 'Chloé', $eMethod);
		$this->pay($eMembershipPaid);

		$document = $this->document($eStructure);

		$offered = fn(Membership $eMembership): array => [
			$this->has($document, $eMembership, '.util-list-swipe [data-ajax="/amap/customer:doPayMembershipCollection"]'),
			$this->has($document, $eMembership, '.dropdown-item[data-ajax="/amap/customer:doPayMembershipCollection"]')
		];

		$this->assertEquals([TRUE, TRUE], $offered($eMembershipKnown), 'une cotisation due au chèque ne se marque pas réglée au glissé, ou ne se marque plus dans la roue');
		$this->assertEquals([FALSE, TRUE], $offered($eMembershipUnknown), 'une cotisation due sans moyen se marque réglée au glissé, sans que le moyen soit demandé');
		$this->assertEquals([FALSE, FALSE], $offered($eMembershipPaid), 'une cotisation réglée se marque réglée une seconde fois');

	}

	public function testASwipedRowInvitesOnlyWhoCanReceiveIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);

		// Commencée avant sa sortie : la sortie supprime une adhésion du jour que personne n'a payée.
		$eMembershipWith = $this->adhere($eStructure, 'Dora', 'Plein', $this->shift('- 30 days'), $this->shift('+ 300 days'), \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK));
		$eMembershipWithout = $this->member($eStructure, 'Émile');

		$this->assertTrue($this->executePageAction('amap/customer:doUpdateEmail', ['id' => $eMembershipWith['customer']['id'], 'origin' => 'list', 'email' => 'zztest.phone.dora@example.org']) instanceof \ViewAction, 'témoin : l\'adresse ne s\'écrit pas');

		$document = $this->document($eStructure);

		$selector = fn(Membership $eMembership) => '.util-list-swipe [href="'.CustomerUi::urlInvite($eMembership['customer']).'"]';

		$this->assertEquals(
			[TRUE, FALSE],
			[
				$this->has($document, $eMembershipWith, $selector($eMembershipWith)),
				$this->has($document, $eMembershipWithout, $selector($eMembershipWithout))
			],
			'le glissé n\'invite pas l\'adhérent qui a une adresse, ou invite celui qui n\'en a pas'
		);

		$data = $this->listData($eStructure);

		// Le salarié du décor n'est membre d'aucune structure : `assertUpdate()` lui refuse la fiche.
		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));

		$this->assertFalse($this->has($this->render($data), $eMembershipWith, '.util-list-swipe'), 'le glissé offre un geste à qui ne peut pas écrire la fiche');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->retire($eMembershipWith['customer']);

		$document = $this->document($eStructure, ['status' => \selling\Customer::INACTIVE]);

		$this->assertEquals(
			[TRUE, FALSE],
			[
				$this->has($document, $eMembershipWith, '.util-list-swipe [data-ajax="/amap/customer:doPayMembershipCollection"]'),
				$this->has($document, $eMembershipWith, $selector($eMembershipWith))
			],
			'une ancienne adhérente ne règle plus sa cotisation au glissé, ou s\'invite encore'
		);

	}

	public function testAPaidFeeIsNotWrittenOnThePhone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethod = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$eMembershipDue = $this->member($eStructure, 'Anouk', $eMethod);
		$eMembershipPaid = $this->member($eStructure, 'Basile', $eMethod);
		$this->pay($eMembershipPaid);

		$document = $this->document($eStructure);

		$this->assertEquals([TRUE, TRUE], $this->shown($document, $eMembershipDue), 'une cotisation à régler, ou son moyen, ne se lit pas au téléphone');
		$this->assertEquals([FALSE, FALSE], $this->shown($document, $eMembershipPaid), 'une cotisation réglée, ou son moyen, s\'écrit sur le rang au téléphone');

	}

	public function testAnOverpaidFeeStaysOnThePhone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// 15,00 € reçus pour 10,00 € dus.
		$eStructure = $this->settle(['Réduit' => 10.0], [\payment\MethodLib::CHECK]);

		$eMethod = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);
		$eMembership = $this->member($eStructure, 'Fanny', $eMethod, 'Réduit');

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eMembership['sale']['id']), new \Collection([
			new \payment\Payment(['method' => $eMethod, 'amountIncludingVat' => 15.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()])
		]));

		$document = $this->document($eStructure);

		$this->assertTrue(str_contains($this->row($document, $eMembership)->innerHTML, 'de trop'), 'témoin : le trop-perçu n\'est pas sur le rang');
		$this->assertEquals([TRUE, TRUE], $this->shown($document, $eMembership), 'une cotisation reçue en trop ne se lit pas au téléphone');

	}

	public function testAZeroIsNotShownInTheHead(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);

		$this->assertEquals('', new CustomerUi()->getFigures($eStructure, 0.0, 0.0, new \Search()), 'rien à encaisser s\'affiche comme un chiffre');
		$this->assertTrue(str_contains(new CustomerUi()->getFigures($eStructure, 15.0, 0.0, new \Search()), '15,00'), 'témoin : la somme à encaisser ne s\'affiche pas');

		$counts = [\selling\Customer::ACTIVE => 3, \selling\Customer::INACTIVE => 0];
		$without = ['membershipDue' => 2, 'withoutEmail' => 0];

		$hidden = function(array $search) use($eStructure, $counts, $without): array {

			$document = \Dom\HTMLDocument::createFromString(new CustomerUi()->getWithout($eStructure, $counts, \selling\Customer::ACTIVE, new \Search($search + ['membershipDue' => FALSE, 'withoutEmail' => FALSE]), $without), LIBXML_NOERROR);

			return array_map(
				fn(string $filter) => $document->querySelector('#'.CustomerUi::getWithoutId($filter))->classList->contains('hide'),
				['membershipDue', 'withoutEmail']
			);

		};

		$this->assertEquals([FALSE, TRUE], $hidden([]), 'un jeton qui ne garde personne s\'affiche, ou celui qui en garde deux est caché');
		$this->assertEquals([FALSE, FALSE], $hidden(['withoutEmail' => TRUE]), 'un jeton choisi qui ne garde plus personne est caché, sans moyen de le retirer');

	}

	public function testAnAddressWrittenInTheListMovesItsChip(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);
		$eMembership = $this->member($eStructure, 'Gaby');

		$action = $this->executePageAction('amap/customer:doUpdateEmail', ['id' => $eMembership['customer']['id'], 'origin' => 'list', 'email' => 'zztest.phone.gaby@example.org']);

		$this->assertTrue($action instanceof \ViewAction, 'témoin : l\'adresse ne s\'écrit pas');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		$chip = function(int $count) use($data): array {

			$data->without['withoutEmail'] = $count;

			$t = new \AjaxTemplate();
			$t->setData($data);

			$view = $this->getView('amap/customer', 'doUpdateEmail');
			new \ReflectionProperty($view, 'callback')->getValue($view)->call($view, $data, $t);

			$names = [];

			foreach($t->formatInstructions() as $instruction) {
				if($instruction[0] !== 'js' and str_contains((string)$instruction[1], CustomerUi::getWithoutId('withoutEmail'))) {
					$names = array_merge($names, array_column($instruction[2], 0));
				}
			}

			return array_values(array_intersect($names, ['addClass', 'removeClass']));

		};

		$this->assertEquals(['addClass'], $chip(0), 'plus personne sans adresse : le jeton reste affiché avec un zéro');
		$this->assertEquals(['removeClass'], $chip(2), 'le jeton reste caché alors que deux adhérents sont sans adresse');

	}

	public function testTheSheetHasItsGesturesAsDiscs(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);
		$eMembership = $this->member($eStructure, 'Hélio');
		$eCustomer = $eMembership['customer'];

		$render = function() use($eCustomer): array {

			$data = $this->sheetData($eCustomer);
			$ui = new CustomerUi();

			$document = \Dom\HTMLDocument::createFromString($ui->getOne($data->e, $data->duties, $data->membershipCreate), LIBXML_NOERROR);

			return [
				$document->querySelectorAll('.util-discs [href="'.CustomerUi::urlUpdate($eCustomer).'"]')->length,
				$document->querySelectorAll('.util-discs [href="'.MembershipUi::urlCreateForCustomer($eCustomer).'"]')->length,
				$document->querySelectorAll('.util-discs .dropdown-item[href^="/amap/customer:retire"]')->length,
				substr_count($ui->getOneTitle($data->e, $data->membership), CustomerUi::urlUpdate($eCustomer))
			];

		};

		$this->assertEquals([1, 1, 1, 0], $render(), 'la fiche n\'a pas ses gestes en disques, une fois chacun, ou les garde dans sa tête');

		$data = $this->sheetData($eCustomer);

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));

		$this->assertFalse(str_contains(new CustomerUi()->getOne($data->e, $data->duties, $data->membershipCreate), 'util-discs'), 'la fiche offre ses gestes à qui ne peut pas l\'écrire');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->retire($eCustomer);

		$this->assertEquals([0, 0, 0, 0], $render(), 'la fiche d\'un ancien adhérent offre les gestes d\'un adhérent');

	}

	public function testOnlyAFeeToPayKeepsItsBadgeInTheHistory(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Plein' => 15.0], [\payment\MethodLib::CHECK]);
		$eMethod = \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK);

		$eMembershipPaid = $this->member($eStructure, 'Inès', $eMethod);
		$this->pay($eMembershipPaid);
		$this->adhereAgain($eStructure, $eMembershipPaid, 'Plein', $this->shift('+ 1 year'), $this->shift('+ 2 years - 1 day'), $eMethod);

		$document = \Dom\HTMLDocument::createFromString(new MembershipUi()->getHistory($this->sheetData($eMembershipPaid['customer'])->cMembership), LIBXML_NOERROR);

		$badges = [];

		foreach($document->querySelectorAll('tbody tr') as $row) {
			$cell = $row->querySelector('td > .badge-dot')->parentElement;
			$badges[] = [str_contains($cell->innerHTML, 'À régler'), $cell->classList->contains('hide-sm-down')];
		}

		$this->assertEquals([[TRUE, FALSE], [FALSE, TRUE]], $badges, 'la cotisation à régler perd son badge au téléphone, ou l\'adhésion réglée garde le sien');

	}

	private function retire(\selling\Customer $eCustomer): void {
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0]), 'témoin : l\'adhérent ne sort pas de l\'AMAP');
	}

	/** Une adhésion d'un an qui commence aujourd'hui. */
	private function member(\structure\Structure $eStructure, string $firstName, \payment\Method $eMethod = new \payment\Method(), string $priceName = 'Plein'): Membership {
		return $this->adhere($eStructure, $firstName, $priceName, \Clock::date(), $this->shift('+ 1 year - 1 day'), $eMethod);
	}

	private function document(\structure\Structure $eStructure, array $get = []): \Dom\HTMLDocument {
		return $this->render($this->listData($eStructure, $get));
	}

	private function render(\stdClass $data): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString(new CustomerUi()->getList($data->eStructure, $data->cCustomer, $data->counts, $data->status, $data->page, $data->columns, $data->membershipCreate, search: $data->search, list: TRUE, eConfiguration: $data->eConfiguration), LIBXML_NOERROR);
	}

	/** Le rang d'un adhérent, retrouvé par le chevron qui ouvre sa fiche. */
	private function row(\Dom\HTMLDocument $document, Membership $eMembership): ?\Dom\Element {
		return $document->querySelector('.util-table-row:has(.util-table-stack-action > a[href="'.CustomerUi::url($eMembership['customer']).'"])');
	}

	private function has(\Dom\HTMLDocument $document, Membership $eMembership, string $selector): bool {
		return $this->row($document, $eMembership)->querySelector($selector) !== NULL;
	}

	/** L'état du règlement et son moyen, chacun lisible ou non au téléphone sur le rang de l'adhérent. */
	private function shown(\Dom\HTMLDocument $document, Membership $eMembership): array {

		$cells = [];

		foreach($this->row($document, $eMembership)->children as $cell) {
			if($cell->firstElementChild?->classList->contains('badge')) {
				$cells = [$cell, $cell->nextElementSibling];
			}
		}

		return array_map(fn(\Dom\Element $cell) => $cell->classList->contains('hide-sm-down') === FALSE, $cells);

	}

}
