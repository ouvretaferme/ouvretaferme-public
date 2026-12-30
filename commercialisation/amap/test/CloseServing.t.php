<?php
namespace amap;

require_once __DIR__.'/SubscriptionFixture.t.php';

/**
 * Ce que le panneau « Fermer l'AMAP » dit de ce qui la retient, qui répétait la même phrase à chaque échéance et le même
 * bouton à chaque contrat.
 *
 * Ce qui s'y prouve :
 * 1. un adhérent tient sur une ligne : ses échéances en une somme, leur nombre et la plus ancienne ;
 * 2. il porte le nom de sa fiche dans l'AMAP, et sa ligne ouvre cette fiche, où sa dette se lit contrat par contrat ;
 * 3. un contrat ouvre sa fiche par sa ligne, sans bouton ;
 * 4. la tête du producteur dit ce qui le retient : ses souscriptions et leur fin, la somme à régler ;
 * 5. un seul producteur est ouvert, plusieurs sont repliés ;
 * 6. des sommes à régler que rien ne nomme se disent, dans la tête et dessous ;
 * 7. chez un producteur sorti, chaque souscription garde « Résilier », et l'e-mail s'annonce une fois.
 *
 * Décor : `SubscriptionFixtureTest`, douze semaines à 50 €, un échéancier d'une échéance par date.
 *
 * Lancement : dev/test package=amap file=CloseServing
 */
class CloseServingTest extends SubscriptionFixtureTest {

	/** Points 1 à 5. */
	public function testAMemberIsOneLine(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription, $dueDates] = $this->debtScene();

		$this->setClock($dueDates[2].' 12:00:00');

		$html = $this->panel($eStructureAmap);
		$text = $this->flatten($html);

		$this->assertTrue(str_contains($text, $eSubscription['customer']->getName().' 150,00 € à régler sur 3 échéances, depuis le '.ContractWaitingUi::getDay($dueDates[0])), 'les échéances de l\'adhérente ne tiennent pas en une ligne, ou sous un autre nom que celui de l\'AMAP');
		$this->assertFalse(str_contains($text, 'Échéance du'), 'chaque échéance garde sa ligne');
		$this->assertTrue(str_contains($html, 'href="'.CustomerUi::url($eSubscription['customer']).'"'), 'la ligne n\'ouvre pas la fiche de l\'adhérente');
		$this->assertFalse(str_contains($text, 'Martine'), 'le bureau lit le nom que le producteur donne à sa cliente');

		$this->assertTrue(str_contains($html, 'href="'.ContractUi::urlContract($eStructureAmap, $eContract).'"'), 'la ligne du contrat n\'ouvre pas sa fiche');
		$this->assertFalse(str_contains($text, 'Voir les adhérents'), 'le contrat garde son bouton');

		$this->assertTrue(str_contains($text, '2 souscriptions jusqu\'au '.ContractWaitingUi::getDay(end($dueDates)).' · 300,00 € à régler'), 'la tête du producteur ne dit pas ce qui le retient');
		$this->assertFalse(str_contains($text, 'des sommes à régler ou à facturer'), 'la phrase sans somme s\'ajoute à des sommes nommées');
		$this->assertEquals(1, substr_count($html, 'class="util-fold util-fold-open'), 'un producteur seul est replié');

		// Le même producteur deux fois : seul compte ici leur nombre.
		$eStructureAmap['cProducerServing'] = new \Collection([$eStructureAmap['cProducerServing']->first(), $eStructureAmap['cProducerServing']->first()]);

		$htmlSeveral = new ProducerUi()->getCloseServing($eStructureAmap);

		$this->assertEquals([2, 0], [substr_count($htmlSeveral, 'class="util-fold-head"'), substr_count($htmlSeveral, 'class="util-fold util-fold-open')], 'plusieurs producteurs s\'ouvrent tous');

	}

	/** Point 6. */
	public function testAnUnnamedDebtIsSaidOnce(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, , , $dueDates] = $this->debtScene();

		$this->setClock($dueDates[2].' 12:00:00');
		$this->panel($eStructureAmap);

		// Un contrat qui court sur facture attend un règlement que `BalanceLib::getUnpaidByContract()` ne nomme pas encore.
		$eProducer = $eStructureAmap['cProducerServing']->first();
		$eProducer['unpaidByCustomer'] = [];

		$text = $this->flatten(new ProducerUi()->getCloseServing($eStructureAmap));

		$this->assertEquals(1, substr_count($text, 'Des sommes restent à régler ou à facturer.'), 'des sommes que rien ne nomme ne se disent pas une fois sous le producteur');
		$this->assertEquals(1, substr_count($text, ' · des sommes à régler ou à facturer'), 'la tête repliée tait des sommes que rien ne nomme');

	}

	/** Point 7. */
	public function testARetiredProducerKeepsItsGesture(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructureAmap, $eContract, $eSubscription] = $this->debtScene();

		// Sans build() : la sortie d'un producteur est éprouvée par `ProducerRetireTest`, seul compte ici son état.
		Producer::model()->update($eContract['producer'], ['status' => Producer::ARCHIVED]);

		$html = $this->panel($eStructureAmap);
		$text = $this->flatten($html);

		$this->assertEquals(2, substr_count($text, 'Résilier'), 'une souscription d\'un producteur sorti ne se résilie plus');
		$this->assertTrue(str_contains($html, 'href="'.SubscriptionUi::urlCancel($eSubscription, Subscription::AMAP).'"'), 'le geste ne mène pas à la résiliation');
		$this->assertEquals(1, substr_count($text, 'recevra un e-mail'), 'l\'e-mail au producteur s\'annonce à chaque souscription');

	}

	/** Le panneau du bureau, `cProducerServing` posé sur la structure. */
	private function panel(\structure\Structure $eStructureAmap): string {

		$this->connect(self::USER);
		$this->forgetSeed();

		CloseLib::fillServing($eStructureAmap);
		CloseLib::fillProducersServing($eStructureAmap);

		return new ProducerUi()->getCloseServing($eStructureAmap);

	}

	/**
	 * Marthe, que le producteur nomme Martine, et Nadège, engagées sur douze dates réglées en douze échéances.
	 *
	 * @return array{\structure\Structure, Contract, Subscription, list<string>} Marthe et les dates des échéances
	 */
	private function debtScene(): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$dueDates = [];

		foreach($cDistribution as $eDistribution) {
			$dueDates[] = $this->getDeliveryDate($eDistribution);
		}

		sort($dueDates);

		// Sans build() : le décor veut un état du contrat, que `ContractPaymentScheduleTest` éprouve.
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => $dueDates,
			'paymentCounts' => [12],
			'paymentMethods' => [$this->methodCash()],
			'paymentMethodDefault' => new \payment\Method(['id' => $this->methodCash()])
		]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Marthe'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Nadège'), $eProduct, $ePoint, $cDistribution);

		// Sans build() : le nom qu'un producteur donne à sa cliente ne dépend pas de l'AMAP, et ce test le veut autre.
		$this->inStructure($this->getStructure($this->structureFirst), function() use($eSubscription) {
			\selling\Customer::model()
				->whereId($eSubscription['customerProducer'])
				->update(['firstName' => 'Martine', 'name' => 'Martine ZZTEST']);
		});

		return [$eStructureAmap, $eContract, SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), $dueDates];

	}

}
