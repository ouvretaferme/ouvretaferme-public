<?php
namespace amap;

/**
 * Ce que le producteur lit de ses ventes avant et après un geste qui les crée ou les annule :
 *
 * 1. l'absence posée sur une date déjà en vente ne disait pas que la vente était annulée ; elle le dit au
 *    producteur, et se tait quand la vente garde un autre panier, quand aucune vente n'existait, et à
 *    l'adhérent, qui n'a pas de vente à suivre ;
 * 2. « Créer les ventes » disait les ventes prêtes sans dire combien : le message compte celles que le geste a
 *    créées, et à part celles qui existaient et reçoivent un panier de plus ;
 * 3. son panneau ne disait pas quand la cagnotte est débitée, ce qui n'arrive qu'à la vente livrée ; un contrat
 *    réglé autrement ne parle pas de cagnotte.
 *
 * Décor : `SaleCreatedFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SaleGestureSaid
 */
class SaleGestureSaidTest extends SaleCreatedFixtureTest {

	public function testAnAbsenceSaysTheSaleItCancels(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, $eSubscription, $eStructureAmap, $eContract, $eProduct, $ePoint] = $this->served();

		$this->tune($eContract, ['absence' => Contract::DEDUCT]);

		$eDistribution = $this->nth($cDistribution, 1);
		$eDistributionShared = $this->nth($cDistribution, 2);

		$this->assertTrue($this->serve($eProducer, $eDistribution), 'témoin : la vente de la date n\'est pas créée');

		$this->assertEquals('Vous avez posé l\'absence, et la vente déjà créée est annulée.', $this->absentSaid($eSubscription, $eDistribution, $this->userProducer), 'le producteur ne lit pas que sa vente est annulée');
		$this->assertEquals([\selling\Sale::CANCELED], array_values($this->sales($eProducer, $eDistribution)->getColumn('preparationStatus')), 'témoin : la vente n\'est pas annulée');

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->engage($eStructureAmap, $eContractOther, $eSubscription['customer'], $eProduct, $ePoint, $cDistribution);

		$this->assertTrue($this->serve($eProducer, $eDistributionShared), 'témoin : la vente des deux paniers n\'est pas créée');

		$this->assertEquals('Vous avez posé l\'absence.', $this->absentSaid($eSubscription, $eDistributionShared, $this->userProducer), 'le message dit annulée une vente qui garde un panier');
		$this->assertEquals('Vous avez posé l\'absence.', $this->absentSaid($eSubscription, $this->nth($cDistribution, 3), $this->userProducer), 'le message dit annulée une vente qui n\'existe pas');

	}

	public function testAMemberDoesNotReadTheSale(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->tune($eContract, ['absence' => Contract::DEDUCT]);

		$eCustomer = $this->customer($eStructureAmap, 'Maëlle', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 2);

		$this->assertTrue($this->serve($eProducer, $eDistribution), 'témoin : la vente de la date n\'est pas créée');

		$this->assertEquals('Vous avez posé l\'absence.', $this->absentSaid($eSubscription, $eDistribution, $this->userEmployee), 'l\'adhérent lit la vente du producteur');
		$this->assertEquals([\selling\Sale::CANCELED], array_values($this->sales($eProducer, $eDistribution)->getColumn('preparationStatus')), 'témoin : la vente n\'est pas annulée');

	}

	public function testCreatingTheSalesSaysHowMany(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, $eSubscription, $eStructureAmap, $eContract, $eProduct, $ePoint] = $this->served();

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Iris'), $eProduct, $ePoint, $cDistribution);

		$eDistribution = $this->nth($cDistribution, 1);

		$this->assertEquals('Vous avez créé 2 ventes.', $this->createSalesSaid($eProducer, $eDistribution), 'le message ne compte pas les ventes créées');

		$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
		$this->engage($eStructureAmap, $eContractOther, $eSubscription['customer'], $eProduct, $ePoint, $cDistribution);

		$this->assertEquals('Vous avez complété 1 vente.', $this->createSalesSaid($eProducer, $eDistribution), 'le message dit créée une vente qui existait');

		$this->engage($eStructureAmap, $eContractOther, $this->customer($eStructureAmap, 'Ulysse'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContractOther, $this->customer($eStructureAmap, 'Zélie'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct), $eSubscription['customer'], $eProduct, $ePoint, $cDistribution);

		$this->assertEquals('Vous avez créé 2 ventes et complété 1 vente existante.', $this->createSalesSaid($eProducer, $eDistribution), 'le message confond les ventes créées et complétées');

	}

	public function testThePanelSaysWhenTheWalletIsDebited(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eProducer, , $cDistribution, , , $eContract] = $this->served();

		$eDistribution = $this->nth($cDistribution, 1);
		$sentence = 'Les cagnottes sont débitées quand les ventes passent en « Livré ».';

		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);
		$this->assertTrue(str_contains($this->panel($eProducer, $eDistribution), $sentence), 'le panneau ne dit pas quand la cagnotte est débitée : '.$this->panel($eProducer, $eDistribution));

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);
		$this->assertFalse(str_contains($this->panel($eProducer, $eDistribution), 'cagnotte'), 'le panneau parle de cagnotte pour un contrat réglé à chaque distribution');

	}

	/** Le message que lit cette personne quand elle pose l'absence. */
	private function absentSaid(Subscription $eSubscription, Distribution $eDistribution, int $user): string {

		$this->connect($user);

		$action = $this->executePageAction('amap/subscriptionDistribution:doAbsent', ['id' => $this->lineOn($eSubscription, $eDistribution)['id']]);

		if(($action instanceof \ReloadAction) === FALSE) {
			throw new \Exception('l\'absence ne se pose pas : '.json_encode($this->executePage('amap/subscriptionDistribution:doAbsent', ['id' => $this->lineOn($eSubscription, $eDistribution)['id']])));
		}

		return AlertUi::getSuccess(
			new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action),
			new \ReflectionProperty(\ReloadAction::class, 'options')->getValue($action)
		);

	}

	/** Le message que rend « Créer les ventes ». */
	private function createSalesSaid(Producer $eProducer, Distribution $eDistribution): string {

		$success = array_find($this->createSales($eProducer, $eDistribution), fn(array $call) => $call['name'] === 'success');

		return ($success === NULL) ? 'aucun message' : $success['arguments'][0];

	}

	/** Chaque appel que la réponse de « Créer les ventes » fait jouer à la page, avec l'élément visé. */
	private function createSales(Producer $eProducer, Distribution $eDistribution): array {

		$this->connect($this->userProducer);

		// Le geste attend la date limite des adhérents, et l'adhérent suivant souscrit avant elle.
		$now = \Clock::datetime();
		$this->setClock($this->opening($eDistribution, -1).' 10:00:00');

		$action = $this->executePageAction('amap/index:doCreateSales', $this->input($eProducer, $eDistribution));

		$this->setClock($now);

		if(($action instanceof \ViewAction) === FALSE) {
			throw new \Exception('les ventes ne se créent pas ('.($action === NULL ? 'aucune action' : get_class($action)).')');
		}

		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		$view = $this->getView('amap/index', 'doCreateSales');
		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		$calls = [];

		foreach($template->formatInstructions() as $instruction) {

			[$selector, $instructionCalls] = ($instruction[0] === 'js') ? ['', $instruction[1]] : [$instruction[1], $instruction[2]];

			foreach($instructionCalls as [$name, $arguments]) {
				$calls[] = ['name' => $name, 'selector' => $selector, 'arguments' => $arguments];
			}

		}

		return $calls;

	}

	private function panel(Producer $eProducer, Distribution $eDistribution): string {

		$this->connect($this->userProducer);

		$data = $this->viewData('amap/index:createSales', $this->input($eProducer, $eDistribution));

		return $this->flatten(new DistributionUi()->createSales($data->eProducer, $data->eDistribution)->body);

	}

	private function input(Producer $eProducer, Distribution $eDistribution): array {
		return ['id' => $eProducer['producer']['id'], 'producer' => $eProducer['id'], 'distribution' => $eDistribution['id']];
	}

}
?>
