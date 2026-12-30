<?php
namespace selling;

/**
 * Une vente de caisse se corrige-t-elle : l'écran du site, l'API et la réception de l'avoir rendent la même réponse
 * (`MarketLib::getMarketCorrect()`). Un geste proposé que le serveur refuse ensuite laisserait le vendeur rendre l'argent
 * d'une vente qui compte toujours.
 *
 * Lancement : dev/test package=selling file=MarketDeviceCorrectRule
 */
class MarketDeviceCorrectRuleTest extends MarketDeviceCorrectFixtureTest {

	/** Ce que l'écran d'un poste ouvert propose pour la vente, relue comme sa page la lit. */
	private function getCorrectScreen(Sale $eSale): ?array {

		$eSale = Sale::model()
			->select(Sale::getSelection() + ['cPayment' => \payment\PaymentTransactionLib::delegateBySale()])
			->whereId($eSale)
			->get();

		MarketLib::applyReplace($eSale, TRUE);

		return $eSale['marketCorrect'];

	}

	/** Ce que l'API répond à `GET marketSale/{id}`. */
	private function getSaleApi(Sale $eSale): array {

		$response = $this->callApi('GET', 'marketSale/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	/**
	 * Une vente payée puis changée par `$change` : l'écran et l'API ne la proposent plus à la correction, et son avoir,
	 * scellé avant le changement, est mis de côté sans que le marché bouge.
	 */
	private function assertCorrectionClosed(string $case, \Closure $change, array $input = []): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarketNew();

		$eSale = $this->receiveUnder($eSaleMarket, $eMarketDevice, 1, $input);

		$this->assertTrue(is_array($this->getCorrectScreen($eSale)), $case.' : l\'écran la propose avant');
		$this->assertTrue(is_array($this->getSaleApi($eSale)['correction']), $case.' : l\'API aussi');

		$correction = $this->getCorrection($eSale, 2, ['key' => $eMarketDevice['key']]);

		$change($eSale);

		$total = $this->getTotal($eSaleMarket);

		$this->assertTrue($this->getCorrectScreen($eSale) === NULL, $case.' : l\'écran ne la propose plus');
		$this->assertTrue($this->getSaleApi($eSale)['correction'] === NULL, $case.' : l\'API non plus');

		$eSaleCredit = $this->send($eSaleMarket, $correction);

		$this->assertFalse($eSaleCredit->exists(), $case.' : l\'avoir n\'entre pas');
		$this->assertEquals(MarketDeviceSetAside::CORRECTION_REFUSED, $eSaleCredit['eMarketDeviceSetAside']['reason'], $case.' : le motif');
		$this->assertEquals($total, $this->getTotal($eSaleMarket), $case.' : la vente compte toujours');

	}

	/** Un marché par cas : le décor n'ouvre qu'un service par clé. */
	private function openMarketNew(): array {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eMarketDevice = $this->takeService($eSaleMarket, '3e9a1c57-8d24-4b6f-a0c3-'.str_pad((string)$eSaleMarket['id'], 12, '0', STR_PAD_LEFT));

		return [$eSaleMarket, $eMarketDevice];

	}

	private function receiveUnder(Sale $eSaleMarket, MarketDevice $eMarketDevice, int $sequence, array $input): Sale {
		return $this->receive($eSaleMarket, $sequence, $input + ['key' => $eMarketDevice['key']]);
	}

	private function getTotal(Sale $eSaleMarket): int {
		return (int)round(Sale::model()->whereId($eSaleMarket)->getValue('priceIncludingVat') * 100);
	}

	private function createCustomerWallet(float $balance): Customer {

		$eCustomer = $this->createCustomerIndividual();
		$eCustomer['structure'] = $this->eStructure;

		\payment\WalletLib::enable($eCustomer, $balance);

		return CustomerLib::getById($eCustomer['id']);

	}

	/** La cagnotte de la vente a été désactivée depuis : la recréditer la rouvrirait. */
	public function testWalletDisabledSinceTheSale(): void {

		$eCustomer = $this->createCustomerWallet(3.0);

		$this->assertCorrectionClosed('cagnotte désactivée', function() use ($eCustomer): void {

			$fw = new \FailWatch();

			\payment\WalletLib::disable(CustomerLib::getById($eCustomer['id']));

			$this->assertTrue($fw->ok(), 'la cagnotte se désactive : '.$fw);

		}, ['customer' => $eCustomer['id'], 'payments' => [['method' => $this->getMethodByFqn(\payment\MethodLib::WALLET)['id'], 'amount' => 300]]]);

	}

	/** Une cagnotte désactivée ne ferme pas une vente du même client qu'elle n'a pas réglée. */
	public function testWalletDisabledDoesNotCloseACashSale(): void {

		$eCustomer = $this->createCustomerWallet(0.0);

		[$eSaleMarket] = $this->openMarket();
		$eSale = $this->receive($eSaleMarket, 1, ['customer' => $eCustomer['id']]);

		\payment\WalletLib::disable(CustomerLib::getById($eCustomer['id']));

		$this->assertTrue(is_array($this->getCorrectScreen($eSale)), 'l\'écran la propose');
		$this->assertTrue(is_array($this->getSaleApi($eSale)['correction']), 'l\'API aussi');
		$this->assertTrue($this->send($eSaleMarket, $this->getCorrection($eSale, 2))->exists(), 'et l\'avoir entre');

	}

	/** Un échange de la caisse en ligne a rendu l'article de la vente sans total négatif. */
	public function testExchangeSinceTheSale(): void {

		$this->assertCorrectionClosed('vente échangée', function(Sale $eSale): void {

			$fw = new \FailWatch();

			$eSaleCredit = SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0));

			SaleLib::creditNote($eSaleCredit);

			$this->assertTrue($fw->ok(), 'l\'avoir de l\'article passe : '.$fw);

			// Hors Lib : le total nul d'un échange, comme dans testCorrectionAfterAnExchangeIsRefused()
			Sale::model()->update($eSaleCredit, ['priceIncludingVat' => 0.0]);

			$this->assertFalse(SaleLib::hasCreditNote($eSale), 'l\'échange n\'est pas un avoir de total négatif');

		});

	}

	/** Un client que la réception retire de toute vente reçue : l'avoir n'aurait plus le client de la vente. */
	public function testCustomerRemovedByTheReception(): void {

		foreach([
			'client désactivé' => ['status' => Customer::INACTIVE],
			'client devenu professionnel' => ['type' => Customer::PRO, 'destination' => NULL],
		] as $case => $values) {

			$eCustomer = $this->createCustomerIndividual();

			// Hors Lib : seul compte l'état de la fiche au moment de l'avoir, et aucun geste de la fiche n'est éprouvé ici
			$this->assertCorrectionClosed($case, fn() => Customer::model()->update($eCustomer, $values), ['customer' => $eCustomer['id']]);

		}

	}

	/** Une vente facturée depuis. */
	public function testInvoiceSinceTheSale(): void {

		$this->assertCorrectionClosed('vente facturée', function(Sale $eSale): void {

			$eInvoice = new Invoice([
				'customer' => $this->createCustomerIndividual(), 'structure' => $eSale['structure'], 'sales' => [$eSale['id']], 'taxes' => $eSale['taxes'],
				'hasVat' => TRUE, 'vatByRate' => [], 'vat' => 0.0, 'priceExcludingVat' => 0.0, 'priceIncludingVat' => 0.0, 'netPriceIncludingVat' => 0.0,
				'date' => \Clock::date(), 'status' => Invoice::DRAFT,
			]);

			// Hors Lib : une vente de marché ne se facture pas par un geste du site, et la règle ne lit que le lien
			Invoice::model()->insert($eInvoice);
			Sale::model()->update($eSale, ['invoice' => $eInvoice]);

		});

	}

	/** Le marché clôturé ferme la correction à l'écran et dans l'API, comme la réception (`MarketDeviceSetAside::AFTER_CLOSE`). */
	public function testClosedMarket(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$correction = $this->getCorrection($eSale, 2);

		Sale::model()->update($eSaleMarket, ['preparationStatus' => Sale::DELIVERED]);

		$this->assertTrue($this->getCorrectScreen($eSale) === NULL, 'l\'écran ne la propose plus');
		$this->assertTrue($this->getSaleApi($eSale)['correction'] === NULL, 'l\'API non plus');
		$this->assertEquals(MarketDeviceSetAside::AFTER_CLOSE, $this->send($eSaleMarket, $correction)['eMarketDeviceSetAside']['reason'], 'le motif');

	}

	/** Une vente réglée par carte ne se corrige pas, même sur un terminal que la caisse ne pilote pas. */
	public function testCard(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1, ['payments' => [['method' => $this->getMethodByFqn(\payment\MethodLib::CARD)['id'], 'amount' => 300]]]);

		$this->assertTrue($this->getCorrectScreen($eSale) === NULL, 'l\'écran ne la propose pas');
		$this->assertTrue($this->getSaleApi($eSale)['correction'] === NULL, 'l\'API non plus');
		$this->assertEquals(MarketDeviceSetAside::CORRECTION_REFUSED, $this->send($eSaleMarket, $this->getCorrection($eSale, 2))['eMarketDeviceSetAside']['reason'], 'le motif');

	}

	/**
	 * Ce que l'API rend suffit à construire l'avoir : l'opposé des lignes et des règlements, scellé, est reçu. Ni le nom du
	 * client, ni la clé ou le secret du service ne sortent.
	 */
	public function testApiGivesWhatTheCreditNoteOpposes(): void {

		[$eSaleMarket] = $this->openMarket();

		$eCustomer = $this->createCustomerIndividual();
		$eSale = $this->receive($eSaleMarket, 1, ['customer' => $eCustomer['id']]);

		$body = $this->getSaleApi($eSale);
		$correction = $body['correction'];

		$this->assertEquals(['sequence', 'seal', 'customer', 'discountPercent', 'discountValue', 'round', 'items', 'payments'], array_keys($correction), 'les champs, sans nom, clé ni secret');
		$this->assertTrue($correction['customer'] === $eCustomer['id'], 'le client par son id');
		$this->assertTrue($body['correctedSale'] === NULL, 'une vente n\'annule rien');
		$this->assertTrue($body['correctedBy'] === NULL, 'aucun avoir ne l\'annule');
		$this->assertEquals(0.0, $body['credited'], 'ni ne rend rien');

		$opposite = fn(array $rows, array $properties): array => array_map(fn(array $row): array => array_map(fn(int $value): int => -1 * $value, array_intersect_key($row, array_flip($properties))) + $row, $rows);

		$eSaleCredit = $this->send($eSaleMarket, $this->getInput(2, [
			'corrects' => ['sequence' => $correction['sequence'], 'seal' => $correction['seal']],
			'soldAt' => \Clock::date().' 09:30:00',
			'customer' => $correction['customer'],
			'discountPercent' => $correction['discountPercent'],
			'discountValue' => $correction['discountValue'],
			'round' => $correction['round'],
			'items' => $opposite($correction['items'], ['number', 'price']),
			'payments' => $opposite($correction['payments'], ['amount']),
		]));

		$this->assertTrue($eSaleCredit->exists(), 'l\'avoir est reçu');
		$this->assertEquals(0, $this->getTotal($eSaleMarket), 'le marché revient à zéro');

		$bodyCredit = $this->getSaleApi($eSaleCredit);

		$this->assertTrue($bodyCredit['correctedSale'] === $eSale['id'], 'l\'avoir dit la vente qu\'il annule');
		$this->assertTrue($bodyCredit['correction'] === NULL, 'et ne se corrige pas');
		$body = $this->getSaleApi($eSale);

		$this->assertTrue($body['correction'] === NULL, 'la vente annulée ne se corrige plus');
		$this->assertTrue($body['correctedBy'] === $eSaleCredit['id'], 'elle dit l\'avoir qui l\'annule');
		$this->assertEquals(3.0, $body['credited'], 'et ce qu\'il a rendu');

	}

	/** L'avoir manuel d'une vente garde le même lien en base sans être celui d'un service : l'API ne le dit pas annuler. */
	public function testManualCreditNoteIsNotACorrection(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);

		$fw = new \FailWatch();

		$eSaleCredit = SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0));

		SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir passe : '.$fw);

		$body = $this->getSaleApi($eSaleCredit);

		$this->assertTrue($body['correctedSale'] === NULL, 'l\'avoir manuel');
		$this->assertTrue($body['correction'] === NULL, 'ne se corrige pas');

		$body = $this->getSaleApi($eSale);

		$this->assertTrue($body['correctedBy'] === NULL, 'la vente n\'est annulée par aucun service');
		$this->assertEquals(3.0, $body['credited'], 'mais dit ce que l\'avoir du site a rendu');

	}

	/** Le mode remplacé depuis est celui que l'avoir rend. */
	public function testReplacedMethodIsTheOneToGiveBack(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eMethodCheck = $this->getMethodByFqn(\payment\MethodLib::CHECK);

		\payment\Payment::model()
			->whereSale($eSale)
			->update(['method' => $eMethodCheck]);

		$this->assertEquals([['method' => $eMethodCheck['id'], 'amount' => 300]], $this->getSaleApi($eSale)['correction']['payments'], 'le mode d\'aujourd\'hui');

	}

	/** Le sceau ne sort que de la vente lue pour elle-même : ni d'une liste, ni de la réponse d'une écriture. */
	public function testOnlyTheSaleReadAloneGivesIt(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);

		$list = $this->callApi('GET', 'market/{id}/salesList', get: ['id' => $eSaleMarket['id']]);

		$this->assertEquals([200, $eSale['id']], [$list['status'], $list['body']['list'][0]['id'] ?? NULL], 'la vente est dans la liste');
		$this->assertFalse(array_key_exists('correction', $list['body']['list'][0]), 'une liste');

		$created = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $this->getInput(2)));

		$this->assertEquals(201, $created['status'], json_encode($created['body']));
		$this->assertFalse(str_contains(json_encode($created['body']), 'correct'), 'une création');

	}

	/** Les ventes d'une liste, chacune avec la vente qu'elle annule et l'avoir qui l'annule. */
	private function getListPairs(Sale $eSaleMarket, array $get = []): array {

		$response = $this->callApi('GET', 'market/{id}/salesList', get: ['id' => $eSaleMarket['id']] + $get);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		return array_map(fn(array $sale): array => [$sale['id'], $sale['correctedSale'], $sale['correctedBy']], $response['body']['list']);

	}

	/** Une liste dit les deux ventes de chaque correction, même quand la page n'en porte qu'une. */
	public function testListGivesBothSalesOfACorrection(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleOther = $this->receive($eSaleMarket, 2);
		$eSaleCredit = $this->send($eSaleMarket, $this->getCorrection($eSale, 3));

		$this->assertTrue($eSaleCredit->exists(), 'l\'avoir entre');

		$pairs = [
			[$eSale['id'], NULL, $eSaleCredit['id']],
			[$eSaleOther['id'], NULL, NULL],
			[$eSaleCredit['id'], $eSale['id'], NULL],
		];

		$this->assertTrue($this->getListPairs($eSaleMarket) === $pairs, 'la liste entière');
		$this->assertTrue($this->getListPairs($eSaleMarket, ['limit' => 1]) === [$pairs[0]], 'la vente, sans son avoir dans la page');
		$this->assertTrue($this->getListPairs($eSaleMarket, ['start' => 3]) === [$pairs[2]], 'l\'avoir, sans sa vente dans la page');

	}

	/** L'avoir manuel d'une vente de poste ne la corrige pas : la liste ne dit rien d'elle, ni de lui s'il est au marché. */
	public function testListIgnoresTheManualCreditNote(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);

		$eSaleCredit = SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0));

		SaleLib::creditNote($eSaleCredit);

		$this->assertEquals($eSale['id'], Sale::model()->whereId($eSaleCredit)->getValue('duplicateOf')['id'] ?? NULL, 'témoin : l\'avoir vise la vente');

		foreach($this->getListPairs($eSaleMarket) as [$id, $correctedSale, $correctedBy]) {
			$this->assertEquals([NULL, NULL], [$correctedSale, $correctedBy], 'la vente '.$id);
		}

	}

	/** Une liste de dix ventes ne coûte pas une requête de plus que celle de deux. */
	public function testListCostsTheSameWhateverItsLength(): void {

		[$eSaleMarket] = $this->openMarket();

		$add = function(int $first) use($eSaleMarket): void {
			$this->assertTrue($this->send($eSaleMarket, $this->getCorrection($this->receive($eSaleMarket, $first), $first + 1))->exists(), 'l\'avoir '.($first + 1));
		};

		$add(1);

		// Un premier appel remplit les caches que les deux mesures trouvent ensuite
		$this->getListPairs($eSaleMarket);

		$count = $this->countQueries(fn() => $this->getListPairs($eSaleMarket));

		array_map($add, [3, 5, 7, 9]);

		$this->assertEquals(10, count($this->getListPairs($eSaleMarket)), 'témoin : dix ventes');
		$this->assertEquals($count, $this->countQueries(fn() => $this->getListPairs($eSaleMarket)), 'les requêtes');

	}

}
?>
