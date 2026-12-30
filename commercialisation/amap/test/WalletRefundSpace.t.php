<?php
namespace amap;

/**
 * Les sommes qu'un producteur a rendues à l'adhérent, dans l'onglet Règlements de son espace.
 *
 * 1. le constat d'origine : l'adhérent ne lisait nulle part ce qu'on lui a rendu. Chaque somme a son jour, son
 *    producteur, son montant et son moyen, tels que le producteur les a saisis par « Rendre » ;
 * 2. elles se lisent sans aucune souscription en cours, et chez l'adhérent sorti de l'AMAP qui a encore son espace ;
 * 3. une opération débitrice que « Rendre » n'a pas écrite n'y est pas ;
 * 4. une somme rendue il y a plus d'un an n'y est plus ;
 * 5. le second adhérent d'un partage n'y lit pas ce qui a été rendu au titulaire ;
 * 6. sans rien de rendu, l'onglet n'a pas de titre pour elles ;
 * 7. le tableau a ses colonnes : le jour, le producteur, le montant et le moyen sont sur une ligne.
 *
 * Lancement : dev/test package=amap file=WalletRefundSpace
 */
class WalletRefundSpaceTest extends WalletOverpaidFixtureTest {

	/** Points 1, 2, 3 et 6. */
	public function testAReturnedSumIsReadWithoutARunningSubscription(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution] = $this->memberScene();

		$this->credit($eSubscription, 60.0);
		$this->move($eSubscription, \payment\Wallet::OUT_MANUAL, -7.0);

		$this->assertEquals([], $this->returned($eStructureAmap), 'une opération débitrice se lit comme une somme rendue');
		$this->assertFalse(str_contains($this->tab($eStructureAmap), 'Sommes rendues'), 'le titre parait sans rien de rendu');

		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));
		$this->refund($eContract, $eSubscription, 12.5, \Clock::date());
		$this->refund($eContract, $eSubscription, 24.5, \Clock::date());

		$this->assertEquals([], $this->running($eStructureAmap), 'témoin : la souscription est encore en cours');
		$this->assertEquals([-12.5, -24.5], $this->returned($eStructureAmap), 'les sommes rendues manquent, ou une autre opération s\'y ajoute');

		$text = $this->tab($eStructureAmap);
		$producer = $this->getStructure($this->structureFirst)['name'];
		$day = \util\DateUi::numeric(\Clock::date(), \util\DateUi::DATE);
		$method = \payment\MethodLib::getById($this->methodCash())['name'];

		$this->assertTrue(str_contains($text, 'Sommes rendues'), 'le bloc manque à l\'onglet Règlements');
		$this->assertTrue(str_contains($text, $day.' '.$producer.' 12,50 € '.$method), 'la ligne ne dit pas le jour, le producteur, le montant et le moyen');
		$this->assertTrue(str_contains($text, $day.' '.$producer.' 24,50 € '.$method), 'la seconde somme manque');

	}

	/**
	 * Point 7. La règle des colonnes est partie avec un autre tableau qui portait la même classe : les quatre
	 * cellules d'une somme se lisaient l'une sous l'autre.
	 */
	public function testTheTableHasItsColumns(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution] = $this->memberScene();

		$this->credit($eSubscription, 60.0);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));
		$this->refund($eContract, $eSubscription, 12.5, \Clock::date());

		preg_match('/Sommes rendues<.*?<div class="util-table ([a-z-]+)/s', $this->html($eStructureAmap), $matches);

		if($this->assertEquals(2, count($matches), 'témoin : le tableau des sommes rendues n\'a pas de classe à lui') === FALSE) {
			return;
		}

		$css = file_get_contents(LIME_DIRECTORY.'/commercialisation/amap/static/css/subscription.css');

		$this->assertEquals(1, preg_match('/^\.'.$matches[1].' \{[^}]*grid-template-columns:/m', $css), 'le tableau « '.$matches[1].' » n\'a pas de colonnes dans sa feuille');

	}

	/** Point 4 : douze mois, le jour anniversaire compris. */
	public function testASumReturnedMoreThanAYearAgoIsGone(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription] = $this->memberScene();

		$this->credit($eSubscription, 60.0);

		$paidAt = \Clock::date();
		$this->refund($eContract, $eSubscription, 12.5, $paidAt);

		$later = fn(string $shift) => new \DateTimeImmutable($paidAt)->modify($shift)->format('Y-m-d').' 10:00:00';

		$this->setClock($later('+12 months'));
		$this->assertEquals([-12.5], $this->returned($eStructureAmap), 'une somme rendue il y a un an jour pour jour est déjà partie');

		$this->setClock($later('+12 months +1 day'));
		$this->assertEquals([], $this->returned($eStructureAmap), 'une somme rendue il y a plus d\'un an se lit encore');

	}

	/** Point 2 : l'espace d'un adhérent sorti, qui tient en une page. */
	public function testAFormerMemberReadsWhatWasReturned(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $cDistribution, $eCustomer] = $this->memberScene();

		$this->credit($eSubscription, 60.0);
		$this->cancelBefore($eSubscription, $this->nth($cDistribution, 0));
		$this->refund($eContract, $eSubscription, 12.5, \Clock::date());

		// Tout est rendu : le solde ne tient plus le bloc à l'écran, les seules sommes rendues le font.
		$this->refund($eContract, $eSubscription, 47.5, \Clock::date());

		// Posé sans `CustomerLib::retire()`, que `HomeRetiredSpaceTest` éprouve avec ses gardes.
		\selling\Customer::model()->update($eCustomer, ['status' => \selling\Customer::INACTIVE]);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$text = $this->flatten($this->renderRoute('amap/'.$eStructureAmap['id']));

		$this->assertTrue(str_contains($text, 'Sommes rendues'), 'l\'ancien adhérent ne lit pas ce qu\'on lui a rendu');
		$this->assertTrue(str_contains($text, '12,50 €'), 'le montant rendu manque à l\'ancien adhérent');

	}

	/** Point 5. */
	public function testTheSecondDoesNotReadWhatTheHolderGotBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Agathe');
		$eCustomerSecond = $this->customer($eStructureAmap, 'Basile', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doUpdateSecond', ['id' => $eSubscription['id'], 'customerSecond' => $eCustomerSecond['id'], 'secondPickup' => Subscription::EITHER]), 'témoin : le second adhérent n\'est pas désigné');

		$this->credit($eSubscription, 60.0);
		$this->refund($eContract, $eSubscription, 12.5, \Clock::date());

		$this->assertEquals([-12.5], WalletRefundLib::getForMember($eCustomer)->makeArray(fn(WalletRefund $eWalletRefund) => $eWalletRefund['wallet']['amount']), 'témoin : la somme n\'est pas rendue au titulaire');
		$this->assertEquals([], $this->returned($eStructureAmap), 'le second adhérent lit la somme rendue au titulaire');

	}

	/** L'adhérent relié au compte salarié du décor, engagé sur toute la saison en échéancier. */
	private function memberScene(): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eCustomer = $this->customer($eStructureAmap, 'Hugo', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		return [$eStructureAmap, $eContract, $eSubscription, $cDistribution, $eCustomer];

	}

	/** « Rendre », par sa route. */
	private function refund(Contract $eContract, Subscription $eSubscription, float $amount, string $paidAt): void {

		$eCustomer = $this->customerProducer($eSubscription);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/wallet:doRefund', [
			'id' => $this->producer($eContract)['id'],
			'customer' => $eCustomer['id'],
			'amount' => (string)$amount,
			'method' => $this->methodCash(),
			'paidAt' => $paidAt
		]), 'témoin : le producteur ne rend pas la somme');

	}

	private function data(\structure\Structure $eStructureAmap): \stdClass {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return $this->viewData(ltrim(HomeUi::urlSpace($eStructureAmap, 'payment'), '/'));

	}

	/** @return list<float> les montants rendus que l'onglet Règlements de l'adhérent connecté reçoit */
	private function returned(\structure\Structure $eStructureAmap): array {
		return $this->data($eStructureAmap)->cWalletRefund->makeArray(fn(WalletRefund $eWalletRefund) => $eWalletRefund['wallet']['amount']);
	}

	/** Les souscriptions de l'adhérent connecté encore en cours, par identifiant. */
	private function running(\structure\Structure $eStructureAmap): array {

		$eCustomer = \selling\CustomerLib::getByUserAndStructure($this->getUser($this->userEmployee), $eStructureAmap);

		return SubscriptionLib::getByAmapAndCustomer($eStructureAmap, $eCustomer)->find(fn(Subscription $eSubscription) => $eSubscription['status'] === Subscription::SIGNED)->getIds();

	}

	private function tab(\structure\Structure $eStructureAmap): string {

		return $this->flatten($this->html($eStructureAmap));

	}

	/** Le balisage du même onglet. */
	private function html(\structure\Structure $eStructureAmap): string {

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		return $this->renderRoute(ltrim(HomeUi::urlSpace($eStructureAmap, 'payment'), '/'));

	}

}
