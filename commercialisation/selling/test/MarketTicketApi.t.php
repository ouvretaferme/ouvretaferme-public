<?php
namespace selling;

/**
 * Ce que l'API donne à la caisse mobile pour imprimer un ticket est ce que le ticket du site écrit : les mentions de la
 * structure et les deux marques par `GET marketConfiguration`, le numéro, l'heure, le numéro sur le poste et la TVA par taux
 * par `GET marketSale/{id}`. Un écart remettrait au client un ticket faux.
 *
 * Lancement : dev/test package=selling file=MarketTicketApi
 */
class MarketTicketApiTest extends MarketDeviceCorrectFixtureTest {

	const KEYS = ['document', 'soldAt', 'marketSequence', 'vatByRate'];

	const MENTIONS = [
		'legalName' => 'EARL des Buttes & <Fils>',
		'legalStreet1' => '12 rue du Pré',
		'legalStreet2' => 'Bâtiment B',
		'legalPostcode' => '63100',
		'legalCity' => 'Clermont-Ferrand',
		'siret' => '12345678900011',
	];

	/** Écrit les mentions de la structure du décor, en base comme sur l'élément que les lectures suivantes reprennent. */
	private function setMentions(array $properties, ?string $vatNumber): void {

		$eStructure = $this->eStructure;

		\structure\Structure::model()->whereId($eStructure)->update($properties);
		$eStructure->conf()['vatNumber'] = $vatNumber;
		\structure\Configuration::model()->whereStructure($eStructure)->update(['vatNumber' => $vatNumber]);
		$this->forgetMemoization();

		foreach($properties as $property => $value) {
			$eStructure[$property] = $value;
		}

	}

	private function getConfiguration(): array {

		$response = $this->callApi('GET', 'marketConfiguration');

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	private function getSaleApi(Sale $eSale): array {

		$response = $this->callApi('GET', 'marketSale/{id}', get: ['id' => $eSale['id']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	/** Le ticket que la page du site imprime pour la vente. */
	private function getTicket(Sale $eSale): string {

		$this->setAdminOnline();
		$this->executePage('doCloseTicket', ['id' => $eSale['id']], $this->getAdmin(), 'POST', 'selling/market');

		$action = $this->executePage('printTicket', ['id' => $eSale['id']], $this->getAdmin(), 'GET', 'selling/market');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new MarketUi()->getTicketContent($data->eSale, $data->size, $data->isDuplicate);

	}

	/** L'en-tête, les numéros et les totaux d'un ticket, tels que l'application les écrirait avec les deux lectures. */
	private function assertSameAsTicket(string $case, Sale $eSale): string {

		$ticket = $this->getTicket($eSale);

		$configuration = $this->getConfiguration();
		$body = $this->getSaleApi($eSale);

		$getTexts = function(string $class) use($ticket): array {
			preg_match_all('#<div class="'.$class.'[^"]*">(.*?)</div>#s', $ticket, $matches);
			return $matches[1];
		};
		$total = fn(string $label, float $value): string => '<span>'.$label.'</span><span>'.\util\TextUi::money($value).'</span>';

		$this->assertEquals([encode($configuration['name'])], $getTexts('pdf-ticket-structure-name'), $case.' : le nom');
		$this->assertEquals($configuration['address'] === NULL ? [] : [\util\TextUi::multiline($configuration['address'])], $getTexts('pdf-ticket-address'), $case.' : l\'adresse');
		$this->assertEquals($configuration['siret'] === NULL ? [] : [s("SIRET : {value}", $configuration['siret'])], $getTexts('pdf-ticket-siret'), $case.' : le SIRET');
		$this->assertEquals(($body['hasVat'] and $configuration['vatNumber'] !== NULL) ? [s("N° de TVA : {value}", $configuration['vatNumber'])] : [], $getTexts('pdf-ticket-vat-number'), $case.' : le numéro de TVA');

		$metas = ['<span>'.s("Ticket n°{value}", $body['document']).'</span><span>'.\util\DateUi::numeric($body['soldAt'], \util\DateUi::DATE_HOUR_MINUTE).'</span>'];

		if($body['marketDevice'] !== NULL) {
			$metas[] = '<span>'.s("Caisse {poste} · n°{sequence}", ['poste' => $body['marketDevice'], 'sequence' => $body['marketSequence']]).'</span>';
		} else {
			$this->assertTrue($body['marketSequence'] === NULL, $case.' : une vente de l\'écran n\'a pas de numéro de poste');
		}

		$this->assertEquals($metas, $getTexts('pdf-ticket-meta'), $case.' : les numéros et l\'heure');

		$totals = [];

		if($body['hasVat']) {

			$totals[] = $total(s("Total HT"), $body['priceExcludingVat']);

			foreach($body['vatByRate'] as $vatByRate) {
				$totals[] = $total(s("dont TVA à {vatRate} %", ['vatRate' => $vatByRate['vatRate']]), $vatByRate['vat']);
			}

		}

		$totals[] = $total(s("Total TTC"), $body['priceIncludingVat']);

		$this->assertEquals($totals, $getTexts('pdf-ticket-total-line'), $case.' : les totaux');

		return $ticket;

	}

	/** Deux taux et une remise de 10 % : chaque montant de l'API est celui du ticket, au centime. */
	public function testTwoRatesWithADiscount(): void {

		$this->setMentions(self::MENTIONS, 'FR12345678900');

		[$eSaleMarket] = $this->openMarket();

		$this->assertTrue($eSaleMarket['hasVat'], 'le marché du décor a la TVA');

		$eItemJam = $this->createItemParent($eSaleMarket, 'Confiture', 5.5, TRUE, 4.35);
		$eItemBasket = $this->createItemParent($eSaleMarket, 'Osier', 20.0, TRUE, 13.7);

		$getItem = fn(Item $eItem, int $number, int $unitPrice, int $price): array => [
			'parent' => $eItem['id'], 'locked' => Item::PRICE, 'number' => $number * 10000, 'unitPrice' => $unitPrice, 'unitPriceInitial' => NULL, 'price' => $price, 'packaging' => NULL
		];

		$eSale = $this->receive($eSaleMarket, 1, [
			'discountPercent' => 10,
			'items' => [$getItem($eItemJam, 3, 43500, 1305), $getItem($eItemBasket, 1, 137000, 1370)],
			'payments' => [['method' => $this->getMethod()['id'], 'amount' => 2408]],
		]);

		$ticket = $this->assertSameAsTicket('deux taux et une remise', $eSale);
		$body = $this->getSaleApi($eSale);

		$this->assertEquals([5.5, 20.0], array_column($body['vatByRate'], 'vatRate'));
		$this->assertEquals(24.08, $body['priceIncludingVat'], 'la remise est déduite');
		$this->assertEquals([26.75, 10], [round(array_sum(array_column($body['items'], 'price')), 2), $body['discountPercent']], 'les lignes sont avant remise');
		$this->assertEquals(24.08, round(array_sum(array_column($body['vatByRate'], 'amountIncludingVat')), 2), 'les taux font le total');
		$this->assertEquals(round($body['priceIncludingVat'] - $body['priceExcludingVat'], 2), round(array_sum(array_column($body['vatByRate'], 'vat')), 2), 'et leur TVA celle de la vente');
		$this->assertTrue(str_contains($ticket, 'EARL des Buttes &amp; &lt;Fils&gt;'), 'le ticket du site encode, l\'API rend le texte');
		$this->assertEquals([1, \Clock::date().' 09:00:00', $eSale['document']], [$body['marketSequence'], $body['soldAt'], $body['document']]);

	}

	/** Sans TVA, ni montant hors taxes, ni taux, ni numéro de TVA sur le ticket. */
	public function testWithoutVat(): void {

		$this->setMentions(self::MENTIONS, 'FR12345678900');

		// Le marché et ses ventes suivent la TVA de la structure
		$this->eStructure->conf()['hasVat'] = FALSE;
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => FALSE]);
		$this->forgetMemoization();

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);

		$ticket = $this->assertSameAsTicket('sans TVA', $eSale);
		$body = $this->getSaleApi($eSale);

		$this->assertEquals([FALSE, []], [$body['hasVat'], $body['vatByRate']]);
		$this->assertFalse(str_contains($ticket, 'FR12345678900'));
		$this->assertEquals('FR12345678900', $this->getConfiguration()['vatNumber'], 'la structure a son numéro, la vente ne l\'imprime pas');

	}

	/** Une mention que la structure n'a pas renseignée est null, et le ticket n'écrit pas sa ligne. */
	public function testMissingMentionsAreNull(): void {

		$this->setMentions(['legalName' => NULL, 'legalStreet1' => NULL, 'legalStreet2' => NULL, 'legalPostcode' => NULL, 'legalCity' => NULL, 'siret' => NULL], NULL);

		[$eSaleMarket] = $this->openMarket();

		$this->assertSameAsTicket('sans mention', $this->receive($eSaleMarket, 1));

		$this->assertEquals([$this->eStructure['name'], NULL, NULL, NULL], array_values(array_intersect_key($this->getConfiguration(), array_flip(['name', 'address', 'siret', 'vatNumber']))), 'le nom d\'usage remplace le nom légal');

	}

	/** Les quatre cas des deux marques, que le ticket du site montre une à la fois. */
	public function testTheTwoMarks(): void {

		$cutOff = new \ReflectionProperty(\main\MainSetting::class, 'cutOff');
		$cutOffInitial = $cutOff->getValue();
		$typeInitial = $this->eStructure['producerType'];

		try {

			foreach([[\structure\Structure::REAL, FALSE], [\structure\Structure::REAL, TRUE], [\structure\Structure::TRAINING, FALSE], [\structure\Structure::TRAINING, TRUE]] as [$type, $isCutOff]) {

				\structure\Structure::model()->whereId($this->eStructure)->update(['producerType' => $type]);
				$this->eStructure['producerType'] = $type;
				$this->forgetMemoization();
				$cutOff->setValue(NULL, $isCutOff);

				$configuration = $this->getConfiguration();

				$this->assertTrue($configuration['notReal'] === ($type === \structure\Structure::TRAINING), $type.' : structure réelle ou non');
				$this->assertTrue($configuration['cutOff'] === $isCutOff, $type.' : instance coupée ou non');

				$expected = $configuration['cutOff'] ? 'SANS VALEUR LÉGALE' : ($configuration['notReal'] ? 'Document sans valeur' : '');

				$this->assertEquals($expected, strip_tags(PdfUi::getWatermark($this->eStructure, \main\MainSetting::isCutOff())), 'la marque du site');
				$this->assertFalse(str_contains(json_encode($configuration), \structure\Structure::TRAINING), 'le type de la structure ne sort pas');

			}

		} finally {
			$cutOff->setValue(NULL, $cutOffInitial);
			$this->eStructure['producerType'] = $typeInitial;
		}

	}

	/** Les marques se lisent sans marché en vente : l'application en a besoin pour un marché clôturé. */
	public function testMarksWithoutASellingMarket(): void {

		[$eSaleMarket] = $this->openMarket();
		Sale::model()->update($eSaleMarket, ['preparationStatus' => Sale::DELIVERED]);

		$configuration = $this->getConfiguration();

		$this->assertFalse(in_array($eSaleMarket['id'], array_column($configuration['markets'], 'id')));
		$this->assertTrue(is_bool($configuration['notReal']) and is_bool($configuration['cutOff']));

	}

	/** Chaque structure lit ses mentions et sa marque, quelle que soit celle lue avant elle. */
	public function testEachStructureReadsItsOwn(): void {

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		$this->setMentions(['producerType' => \structure\Structure::REAL] + self::MENTIONS, 'FR12345678900');

		\structure\Structure::model()->whereId($eStructureOther)->update(['producerType' => \structure\Structure::TRAINING, 'legalName' => 'GAEC du Vallon', 'siret' => '98765432100022']);
		$this->forgetMemoization();

		$get = function(int $structure): array {
			\api\ApiSetting::$devAccessToken = fn() => $this->getDevAccessToken($structure);
			return array_values(array_intersect_key($this->getConfiguration(), array_flip(['name', 'siret', 'notReal'])));
		};

		$own = ['EARL des Buttes & <Fils>', '12345678900011', FALSE];

		$this->assertEquals($own, $get($this->eStructure['id']));
		$this->assertEquals(['GAEC du Vallon', '98765432100022', TRUE], $get($eStructureOther['id']));
		$this->assertEquals($own, $get($this->eStructure['id']));

	}

	/** Une vente reprise d'une mise de côté garde le numéro du ticket que l'appareil a remis. */
	public function testResumedSaleGivesTheNumberOfItsSetAside(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();
		$this->returnService($eMarketDevice, 0);

		$eMarketDeviceSetAside = $this->send($eSaleMarket, $this->getInput(1))['eMarketDeviceSetAside'];

		$fw = new \FailWatch();
		$eSale = MarketLib::resumeFromMarket(new MarketDeviceSetAside(['id' => $eMarketDeviceSetAside['id']]), $this->getAdmin());
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$eSale = SaleLib::getById($eSale['id']);
		$this->assertTrue($eSale['marketSequence'] === NULL, 'la vente reprise n\'a pas de numéro');

		$this->assertSameAsTicket('vente reprise', $eSale);
		$this->assertEquals(1, $this->getSaleApi($eSale)['marketSequence']);

	}

	/** Une vente saisie à l'écran porte l'heure de son paiement, et celle qui n'est pas payée n'en a pas. */
	public function testSaleOfTheScreen(): void {

		$eSaleMarket = $this->createMarketOnline(['preparationStatus' => Sale::SELLING]);

		$created = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']]);
		$this->assertEquals(201, $created['status'], json_encode($created['body']));

		$eSale = SaleLib::getById($created['body']['id']);
		$get = ['id' => $eSale['id']];

		$this->assertEquals(201, $this->callApi('POST', 'marketSaleItem', body: [
			'sale' => $eSale['id'], 'parent' => $this->getItemParent($eSaleMarket['id'])['id'], 'locked' => Item::PRICE, 'number' => 2, 'unitPrice' => 3.0, 'unitPriceInitial' => NULL, 'price' => NULL, 'packaging' => NULL
		])['status']);
		$this->assertTrue($this->getSaleApi($eSale)['soldAt'] === NULL, 'une vente en cours n\'a pas d\'heure de vente');

		$this->assertEquals(200, $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $this->getMethod()['id']], get: $get)['status']);
		$this->assertEquals(200, $this->callApi('PATCH', 'marketSale/{id}/pay', get: $get)['status']);

		// Par le modèle : l'heure du paiement et celle où la vente a été commencée se distinguent
		Sale::model()->update($eSale, ['createdAt' => \Clock::date().' 09:00:00', 'statusAt' => \Clock::date().' 09:20:00']);

		$eSale = SaleLib::getById($eSale['id']);

		$this->assertSameAsTicket('vente de l\'écran', $eSale);
		$this->assertEquals(\Clock::date().' 09:20:00', $this->getSaleApi($eSale)['soldAt']);

		Sale::model()->update($eSale, ['preparationStatus' => Sale::CANCELED]);
		$this->assertTrue($this->getSaleApi($eSale)['soldAt'] === NULL, 'une vente annulée non plus');

	}

	/** La caisse du site ne donne pas de ticket à l'avoir d'un appareil : sans heure, l'application n'en imprime pas non plus. */
	public function testCreditNoteOfADeviceHasNoTicket(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleCredit = SaleLib::getById($this->send($eSaleMarket, $this->getCorrection($eSale, 2))['id']);

		$this->assertTrue($eSaleCredit->isMarketDeviceCorrection() and $eSaleCredit['preparationStatus'] === Sale::DELIVERED, 'l\'avoir est livré');
		$this->assertFalse($eSaleCredit->acceptSendTicket(), 'le site ne donne pas de ticket');

		$body = $this->getSaleApi($eSaleCredit);

		$this->assertEquals($eSale['id'], $body['correctedSale']);
		$this->assertTrue($body['soldAt'] === NULL, 'l\'heure de l\'avoir : '.json_encode($body['soldAt']));
		$this->assertTrue($this->getSaleApi($eSale)['soldAt'] !== NULL, 'la vente garde la sienne');

	}

	/** Ces valeurs ne sortent que de la vente lue pour elle-même. */
	public function testOnlyTheSaleReadAloneGivesThem(): void {

		[$eSaleMarket] = $this->openMarket();
		$this->receive($eSaleMarket, 1);

		$list = $this->callApi('GET', 'market/{id}/salesList', get: ['id' => $eSaleMarket['id']]);
		$created = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $this->getInput(2)));

		$this->assertEquals([200, 201], [$list['status'], $created['status']], json_encode($created['body']));
		$this->assertEquals([[], []], [array_intersect(self::KEYS, array_keys($list['body']['list'][0])), array_intersect(self::KEYS, array_keys($created['body']))]);

	}

}
?>
