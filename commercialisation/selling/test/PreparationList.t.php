<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La préparation des commandes parcourt une liste de ventes gardée sur l'adhésion (`Member::viewSellingPreparing`).
 * Cette liste ne vient que de `PreparationLib::start()`, qui relit chaque vente en base : la route qui quitte la
 * préparation la vide et n'enregistre rien de ce qu'elle reçoit. Une liste déjà enregistrée qui porterait autre chose
 * que des identifiants se lit sans que ce texte entre dans la requête.
 *
 * Lancement : dev/test package=selling file=PreparationList
 */
class PreparationListTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Member::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Propriété de processus : la transaction ne l'annule pas
		\structure\MemberLib::clearCache();

	}

	public function testStartKeepsConfirmedSalesInOrder(): void {

		[$eSale1, $eSale2, $eSale3] = $this->createSales();
		$eSaleDelivered = $this->createSale();

		$this->openSale($eSale2, ['prepare' => implode(',', [$eSale3['id'], $eSaleDelivered['id'], 'texte', $eSale1['id'], $eSale2['id']])]);

		$this->assertEquals([$eSale3['id'], $eSale1['id'], $eSale2['id']], array_values($this->getStored()), 'les ventes confirmées, dans l\'ordre demandé, sans la vente livrée ni le texte');

		$preparing = $this->getPreparing($eSale1);

		$this->assertEquals(3, $preparing['count'], 'trois commandes à préparer');
		$this->assertEquals(2, $preparing['position'], 'la deuxième');
		$this->assertEquals($eSale3['id'], $preparing['before']['id'], 'la précédente suit l\'ordre demandé');
		$this->assertEquals($eSale2['id'], $preparing['after']['id'], 'la suivante aussi');

	}

	public function testStoredTextStaysOutOfTheQuery(): void {

		[$eSale1, $eSale2, $eSale3] = $this->createSales();

		$this->store([$eSale3['id'], $eSale1['id'], 'texte', $eSale2['id']]);

		$preparing = $this->getPreparing($eSale1);

		$this->assertEquals(3, $preparing['count'], 'le texte ne compte pas pour une commande');
		$this->assertEquals($eSale3['id'], $preparing['before']['id'], 'l\'ordre des identifiants est gardé');
		$this->assertEquals($eSale2['id'], $preparing['after']['id'], 'l\'ordre des identifiants est gardé après le texte');

	}

	public function testLeavingStoresNothingReceived(): void {

		[$eSale1, $eSale2] = $this->createSales();

		foreach([
			'sans liste, ce que l\'écran envoie' => [],
			'une liste de texte' => ['viewSellingPreparing' => ['texte']],
			'une liste d\'identifiants' => ['viewSellingPreparing' => [(string)$eSale2['id']]],
		] as $label => $input) {

			$this->store([$eSale1['id']]);
			$this->assertEquals([$eSale1['id']], $this->getStored(), $label.' : une préparation est en cours');

			$thrown = $this->leave($this->getAdmin(), $input);

			$this->assertEquals(\RedirectAction::class, get_class($thrown), $label.' : '.$this->describeThrown($thrown));

			if($thrown instanceof \RedirectAction) {
				$this->assertEquals(\structure\StructureUi::urlSellingSalesAll($this->eStructure), new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown), $label.' : retour à la liste des ventes');
			}

			$this->assertEquals(NULL, $this->getStored(), $label.' : la préparation est quittée et rien n\'est enregistré');

		}

	}

	public function testOtherMemberCannotLeave(): void {

		[$eSale1] = $this->createSales();

		$this->store([$eSale1['id']]);

		$eUser = \user\UserLib::getByEmail('decor.a1.referent@example.org');

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte decor.a1.referent@example.org') === FALSE) {
			return;
		}

		$thrown = $this->leave($eUser, []);

		$this->assertEquals(\NotAllowedAction::class, get_class($thrown), 'une autre personne est refusée : '.$this->describeThrown($thrown));
		$this->assertEquals([$eSale1['id']], $this->getStored(), 'la préparation reste en cours');

	}

	/** Une commande passée par le client ne se prépare qu'à la fin des commandes, et l'écran le dit au lieu de montrer un geste refusé. */
	public function testAnOpenOrderHidesTheGesture(): void {

		[$eSale] = $this->createSales();

		$eSale = SaleLib::getById($eSale);
		$eSale['customer']['user'] = $eSale['createdBy'];

		foreach([
			[NULL, TRUE, 'témoin : une vente sans boutique se prépare'],
			['2026-12-20 12:00:00', TRUE, 'les commandes sont closes'],
			['2027-01-13 12:00:00', FALSE, 'les commandes sont ouvertes'],
		] as [$orderEndAt, $isShown, $message]) {

			$this->setClock('2026-12-24 12:00:00');

			$eSale['shopDate'] = ($orderEndAt === NULL) ? new \shop\Date() : new \shop\Date([
				'id' => 1,
				'status' => \shop\Date::ACTIVE,
				'deliveryDate' => '2027-01-14',
				'orderStartAt' => '2026-12-01 12:00:00',
				'orderEndAt' => $orderEndAt,
			]);

			$h = new PreparationUi()->getSummary($eSale, new \Collection(), ['before' => new Sale(), 'after' => new Sale()]);

			$this->assertEquals($isShown, str_contains($h, '/selling/sale:doUpdatePreparedCollection'), $message.', bouton');
			$this->assertEquals($isShown === FALSE, str_contains($h, '13 janvier'), $message.', fin des commandes');

		}

	}

	/** Trois commandes à préparer, dans l'ordre de leur création. */
	private function createSales(): array {
		return array_map(fn(): Sale => $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]), range(1, 3));
	}

	private function openSale(Sale $eSale, array $input): void {

		$thrown = $this->replayPage('selling/sale', '/vente/{id}', 'GET', $this->getAdmin(), ['id' => (string)$eSale['id']] + $input);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de la vente s\'ouvre : '.$this->describeThrown($thrown));

	}

	private function leave(\user\User $eUser, array $input): \Throwable {
		return $this->replayPage('structure/member', 'doUpdateSellingPreparing', 'POST', $eUser, ['id' => (string)$this->getMember()['id']] + $input);
	}

	private function getPreparing(Sale $eSale): ?array {

		\structure\MemberLib::clearCache();

		return PreparationLib::getPreparing(\structure\StructureLib::getById($this->eStructure), SaleLib::getById($eSale));

	}

	private function getMember(): \structure\Member {

		// Lu avant la requête : il passe lui aussi par le modèle des adhésions
		$eUser = $this->getAdmin();

		return \structure\Member::model()
			->select(['id', 'viewSellingPreparing'])
			->whereStructure($this->eStructure)
			->whereUser($eUser)
			->get();

	}

	private function getStored(): ?array {
		return $this->getMember()['viewSellingPreparing'];
	}

	private function store(array $ids): void {

		$eMember = $this->getMember();
		\structure\Member::model()->update($eMember, ['viewSellingPreparing' => $ids]);

		\structure\MemberLib::clearCache();

	}

}
?>
