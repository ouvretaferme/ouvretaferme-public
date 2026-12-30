<?php
namespace selling;

/**
 * Le ticket imprimé par la caisse mobile, dit au serveur par l'API : l'acte d'une vente que l'appareil a encaissée, seul
 * (`PATCH marketDevice/{id}/ticket`) ou joint à l'envoi (`ticketSeal` de `POST marketSale`), et la vente d'un autre appareil,
 * fermée avant d'être imprimée (`PATCH marketSale/{id}/closeTicket`). Un ticket oublié laisserait sortir un second original,
 * et une fermeture signée du compte de l'API ne dirait pas qui l'a imprimé.
 *
 * `MarketDeviceTicket` juge le même acte par la caisse du site, `MarketDeviceCorrectLock` les demandes simultanées.
 *
 * Lancement : dev/test package=selling file=MarketMobileTicketApi
 */
class MarketMobileTicketApiTest extends MarketDeviceCorrectFixtureTest {

	const TICKET_KEY = '0123456789abcdef0123456789abcdef';
	const TICKET_KEY_OTHER = 'fedcba9876543210fedcba9876543210';

	private function sealTicket(MarketDevice $eMarketDevice, int $sequence): string {
		return MarketDeviceLib::sealTicket($this->getSecret($eMarketDevice['key']), $eMarketDevice, $sequence);
	}

	/** L'acte seul, sous la clé personnelle de l'administrateur, dont la session est le compte de l'API. */
	private function ticket(MarketDevice $eMarketDevice, int $sequence, ?string $seal = NULL): array {
		return $this->callApi('PATCH', 'marketDevice/{id}/ticket', body: ['sequence' => $sequence, 'ticketSeal' => $seal ?? $this->sealTicket($eMarketDevice, $sequence)], get: ['id' => $eMarketDevice['id']]);
	}

	private function closeTicket(Sale $eSale, string $ticketKey = self::TICKET_KEY): array {
		return $this->callApi('PATCH', 'marketSale/{id}/closeTicket', body: ['ticketKey' => $ticketKey], get: ['id' => $eSale['id']]);
	}

	/** La clé de renvoi survit au retour en arrière de la méthode, qui la retire donc elle-même. */
	private function deleteTicketKeys(Sale $eSale): void {

		foreach([$this->getAdmin(), $this->getDecorUser(self::SELLER)] as $eUser) {

			foreach([self::TICKET_KEY, self::TICKET_KEY_OTHER] as $ticketKey) {
				\Cache::redis()->delete('selling-market-ticket-original-'.$eSale['id'].'-'.$eUser['id'].'-'.$ticketKey);
			}

		}

	}

	private function postSale(Sale $eSaleMarket, array $input, array $body = []): array {
		return $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $input) + $body);
	}

	private function countLogs(): int {

		return \securing\Log::model()
			->whereEvent(\securing\LogSetting::EVENT_SELLING_MARKET_DEVICE_TICKET_REFUSED)
			->count();

	}

	private function assertOpen(Sale $eSale, string $case): void {
		$this->assertFalse(Sale::model()->whereId($eSale)->getValue('closed'), $case.' : la vente ne se ferme pas');
	}

	private function assertClosedBy(\user\User $eUser, Sale $eSale, string $case): void {

		$eSaleClosed = SaleLib::getById($eSale['id']);

		$this->assertTrue($eSaleClosed['closed'], $case.' : la vente est fermée');
		$this->assertEquals($eUser['id'], $eSaleClosed['closedBy']['id'] ?? NULL, $case.' : au nom de la personne du jeton');

	}

	/** L'acte ferme la vente une fois pour toutes, et le mode de règlement avec elle. */
	public function testTheActClosesTheSale(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleOther = $this->receive($eSaleMarket, 2);
		$logs = $this->countLogs();

		$this->setClock(\Clock::date().' 12:00:00');

		$response = $this->ticket($eMarketDevice, 1);

		$this->assertEquals([200, $eMarketDevice['id']], [$response['status'], $response['body']['id'] ?? NULL], json_encode($response['body']));
		$this->assertClosedBy($this->getAdmin(), $eSale, 'sous une clé personnelle');
		$this->assertOpen($eSaleOther, 'l\'autre vente du poste');

		$this->setClock(\Clock::date().' 12:05:00');

		$this->assertEquals([200, $response['body']], array_values(array_intersect_key($this->ticket($eMarketDevice, 1), ['status' => 1, 'body' => 1])), 'l\'acte renvoyé rend la même réponse');
		$this->assertEquals(\Clock::date().' 12:00:00', Sale::model()->whereId($eSale)->getValue('closedAt'), 'sans refermer la vente');
		$this->assertEquals($logs, $this->countLogs(), 'un acte pris ne se journalise pas');

		$replacedAt = \Clock::date().' 12:01:00';
		$from = $this->getMethod()['id'];
		$to = $this->getMethodByFqn(\payment\MethodLib::CHECK)['id'];

		$this->assertRefused('replace_closed', 412, $this->callApi('PATCH', 'marketDevice/{id}/replacePayment', body: [
			'sequence' => 1, 'from' => $from, 'to' => $to, 'replacedAt' => $replacedAt,
			'replaceSeal' => MarketDeviceLib::sealReplace($this->getSecret(self::KEY), $eMarketDevice, 1, $from, $to, $replacedAt),
		], get: ['id' => $eMarketDevice['id']]), 'le mode de règlement sous le poste');
		$this->assertRefused('accept_market_sale_update', 412, $this->callApi('PATCH', 'marketSale/{id}/payment', body: ['method' => $to], get: ['id' => $eSale['id']]), 'le mode de règlement de la vente');

		try {
			$this->assertEquals([200, 'duplicate'], [$this->closeTicket($eSale)['status'], $this->closeTicket($eSale)['body']['ticket'] ?? NULL], 'l\'original est déjà sorti');
		} finally {
			$this->deleteTicketKeys($eSale);
		}

	}

	/** Le vendeur parle pour son poste, et l'administrateur ne parle pas à sa place. */
	public function testOnlyTheTakerSaysHisTicket(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eUser = $this->getSeller(self::SELLER);
		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY, eUser: $eUser);

		$body = ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $this->getInput(1));
		$sale = $this->callAs($eUser, 'POST', 'marketSale', body: $body);
		$this->assertEquals(201, $sale['status'], json_encode($sale['body']));

		$eSale = SaleLib::getById($sale['body']['id']);
		$logs = $this->countLogs();

		$this->assertRefused('market_device_not_owner', 403, $this->ticket($eMarketDevice, 1), 'l\'administrateur sous le poste du vendeur');
		$this->assertOpen($eSale, 'autre preneur');
		$this->assertEquals($logs, $this->countLogs(), 'un refus qui se renvoie ne se journalise pas');

		$response = $this->callAs($eUser, 'PATCH', 'marketDevice/{id}/ticket', ['id' => $eMarketDevice['id']], ['sequence' => 1, 'ticketSeal' => $this->sealTicket($eMarketDevice, 1)]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertClosedBy($eUser, $eSale, 'sous le jeton du vendeur');

	}

	/** Un ticket sorti sans réseau arrive parfois après la fermeture du poste ou du marché. */
	public function testTheActArrivesAfterTheReturnAndTheClosing(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$this->returnService($eMarketDevice, 1);

		$this->assertEquals(200, $this->ticket($eMarketDevice, 1)['status'], 'poste rendu');
		$this->assertClosedBy($this->getAdmin(), $eSale, 'poste rendu');

		$this->assertEquals(200, $this->closeFromApi($eSaleMarket)['status'], 'le marché se clôt');
		$this->assertEquals(200, $this->ticket($eMarketDevice, 1)['status'], 'marché clos');

	}

	/** Les trois refus que l'appareil oublie laissent chacun une ligne au journal, seule trace d'un original ignoré du serveur. */
	public function testDefinitiveRefusalsAreLogged(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eSaleCorrected = $this->receive($eSaleMarket, 2);
		$this->assertTrue($this->send($eSaleMarket, $this->getCorrection($eSaleCorrected, 3))->exists(), 'l\'avoir entre');

		foreach([
			'sceau faux' => ['ticket_seal', 412, 1, 'faux'],
			'sceau d\'une autre vente' => ['ticket_seal', 412, 1, $this->sealTicket($eMarketDevice, 2)],
			'sceau faux d\'un numéro inconnu' => ['ticket_seal', 412, 9, 'faux'],
			'numéro inconnu' => ['unknown_sale', 404, 9, NULL],
			'vente annulée par un avoir' => ['ticket_corrected', 412, 2, NULL],
		] as $case => [$code, $status, $sequence, $seal]) {

			$logs = $this->countLogs();

			$this->assertRefused($code, $status, $this->ticket($eMarketDevice, $sequence, $seal), $case);
			$this->assertEquals($logs + 1, $this->countLogs(), $case.' : une ligne au journal');

		}

		$this->assertOpen($eSale, 'actes faux');
		$this->assertOpen($eSaleCorrected, 'acte après l\'avoir');

		$eLog = \securing\Log::model()
			->select(['data'])
			->whereEvent(\securing\LogSetting::EVENT_SELLING_MARKET_DEVICE_TICKET_REFUSED)
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertEquals([self::KEY, 2], [$eLog['data']['key'], $eLog['data']['sequence']], 'la ligne nomme le poste et la vente');

	}

	public function testInvalidBodiesAreRefusedWithoutALog(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$seal = $this->sealTicket($eMarketDevice, 1);
		$logs = $this->countLogs();

		foreach([
			'corps vide' => [],
			'numéro absent' => ['ticketSeal' => $seal],
			'numéro en texte' => ['sequence' => '1', 'ticketSeal' => $seal],
			'numéro nul' => ['sequence' => NULL, 'ticketSeal' => $seal],
			'sceau absent' => ['sequence' => 1],
			'sceau en tableau' => ['sequence' => 1, 'ticketSeal' => [$seal]],
		] as $case => $body) {
			$this->assertRefused('MarketDevice::ticketInput', 400, $this->callApi('PATCH', 'marketDevice/{id}/ticket', body: $body, get: ['id' => $eMarketDevice['id']]), $case);
		}

		foreach(['numéro négatif' => -1, 'numéro nul' => 0, 'numéro immense' => 99999999999] as $case => $sequence) {
			$this->assertRefused('Sale::marketSequence.check', 400, $this->ticket($eMarketDevice, $sequence, $seal), $case);
		}

		$this->assertOpen($eSale, 'corps refusés');
		$this->assertEquals($logs, $this->countLogs(), 'rien au journal');

	}

	/** Ni le poste ni la vente d'une autre structure ne s'atteignent, et une clé en lecture n'écrit rien. */
	public function testNothingCrossesTheStructureNorTheScope(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();
		$eSale = $this->receive($eSaleMarket, 1);

		$eStructureForeign = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		$eSaleMarketForeign = $this->createMarketForeign($eStructureForeign, self::KEY_OTHER);
		$eMarketDeviceForeign = MarketDeviceLib::getByKey($eSaleMarketForeign, self::KEY_OTHER);

		$this->assertRefused('not_found', 404, $this->ticket($eMarketDeviceForeign, 1), 'le poste d\'une autre structure');

		$eSaleForeign = new Sale([
			'structure' => $eStructureForeign,
			'customer' => new Customer(),
			'marketParent' => $eSaleMarketForeign,
			'profile' => Sale::SALE_MARKET,
			'type' => Customer::PRIVATE,
			'taxes' => Sale::INCLUDING,
			'hasVat' => FALSE,
			'preparationStatus' => Sale::DELIVERED,
			'deliveredAt' => \Clock::date(),
		]);

		$this->inStructure($eStructureForeign, fn() => Sale::model()->insert($eSaleForeign));

		$this->assertRefused('not_found', 404, $this->closeTicket($eSaleForeign), 'la vente d\'une autre structure');
		$this->assertRefused('not_found', 404, $this->closeTicket($eSaleMarket), 'un marché n\'est pas une vente de caisse');

		\api\ApiSetting::$devScopes = ['commercialisation.market:read'];

		$this->assertEquals([403, 403], [$this->ticket($eMarketDevice, 1)['status'], $this->closeTicket($eSale)['status']], 'une clé en lecture');

		\api\ApiSetting::$devScopes = self::SCOPES;

		$this->assertOpen($eSale, 'rien ne passe');
		$this->assertOpen($eSaleForeign, 'rien ne passe');

	}

	/** L'acte part avec la vente : reçue, renvoyée ou mise de côté, elle garde son verdict et la réponse dit s'il est pris. */
	public function testTheActJoinedToTheSale(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$without = $this->postSale($eSaleMarket, $this->getInput(1));
		$this->assertEquals([201, FALSE], [$without['status'], array_key_exists('ticket', $without['body'])], 'sans acte, la réponse n\'en dit rien');

		$with = $this->postSale($eSaleMarket, $this->getInput(2), ['ticketSeal' => $this->sealTicket($eMarketDevice, 2)]);
		$eSale = new Sale(['id' => $with['body']['id']]);

		$this->assertEquals([201, TRUE, TRUE], [$with['status'], $with['body']['ticket'] ?? NULL, $with['body']['closed'] ?? NULL], json_encode($with['body']));
		$this->assertClosedBy($this->getAdmin(), $eSale, 'acte joint');

		$again = $this->postSale($eSaleMarket, $this->getInput(2), ['ticketSeal' => $this->sealTicket($eMarketDevice, 2)]);
		$this->assertEquals([200, TRUE, $eSale['id']], [$again['status'], $again['body']['ticket'] ?? NULL, $again['body']['id']], 'le même envoi renvoyé');

		// La vente partie sans son acte le reçoit au renvoi
		$late = $this->postSale($eSaleMarket, $this->getInput(1), ['ticketSeal' => $this->sealTicket($eMarketDevice, 1)]);
		$this->assertEquals([200, TRUE, TRUE], [$late['status'], $late['body']['ticket'] ?? NULL, $late['body']['closed']], 'l\'acte joint au renvoi');

	}

	public function testAFalseJoinedActNeverChangesTheVerdict(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$logs = $this->countLogs();
		$sequence = 0;

		foreach([
			'sceau faux' => 'faux',
			'sceau d\'un autre numéro' => $this->sealTicket($eMarketDevice, 99),
			'nombre' => 12,
			'tableau' => ['faux'],
			'faux' => FALSE,
		] as $case => $seal) {

			$response = $this->postSale($eSaleMarket, $this->getInput(++$sequence), ['ticketSeal' => $seal]);

			$this->assertEquals([201, FALSE, FALSE], [$response['status'], $response['body']['ticket'] ?? NULL, $response['body']['closed'] ?? NULL], $case.' : '.json_encode($response['body']));

		}

		$this->assertEquals($logs, $this->countLogs(), 'l\'acte repart seul, rien ne se journalise encore');

		$eSale = $this->receive($eSaleMarket, 10);
		$this->assertTrue($this->send($eSaleMarket, $this->getCorrection($eSale, 11))->exists(), 'l\'avoir entre');

		$corrected = $this->postSale($eSaleMarket, $this->getInput(10), ['ticketSeal' => $this->sealTicket($eMarketDevice, 10)]);
		$this->assertEquals([200, FALSE], [$corrected['status'], $corrected['body']['ticket'] ?? NULL], 'une vente déjà annulée par un avoir');

		$response = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id'], 'ticketSeal' => $this->sealTicket($eMarketDevice, 1)]);
		$this->assertEquals([400, 'MarketDevice::key.required'], [$response['status'], $response['body'][0]['code'] ?? NULL], 'un acte sans poste');

	}

	/** Une vente mise de côté garde son ticket, joint ou envoyé seul, et la vente reprise ne sort plus d'original. */
	public function testASaleSetAsideKeepsItsTicket(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();
		$this->returnService($eMarketDevice, 0);

		$joined = $this->postSale($eSaleMarket, $this->getInput(1), ['ticketSeal' => $this->sealTicket($eMarketDevice, 1)]);
		$this->assertEquals([202, TRUE], [$joined['status'], $joined['body']['ticket'] ?? NULL], json_encode($joined['body']));

		$falsified = $this->postSale($eSaleMarket, $this->getInput(2), ['ticketSeal' => 'faux']);
		$this->assertEquals([202, FALSE], [$falsified['status'], $falsified['body']['ticket'] ?? NULL], json_encode($falsified['body']));

		$aside = fn(array $response): MarketDeviceSetAside => MarketDeviceSetAside::model()->select(MarketDeviceSetAside::getSelection())->whereId($response['body']['setAside']['id'])->get();

		$this->assertEquals([TRUE, FALSE], [$aside($joined)['ticket'], $aside($falsified)['ticket']], 'seul l\'acte juste se garde');

		$resume = function(array $response): Sale {

			$fw = new \FailWatch();
			$eSale = MarketLib::resumeFromMarket(new MarketDeviceSetAside(['id' => $response['body']['setAside']['id']]), $this->getAdmin());
			$this->assertTrue($fw->ok(), json_encode($fw->get()));

			return SaleLib::getById($eSale['id']);

		};

		$this->assertTrue($resume($joined)['closed'], 'la vente reprise nait fermée');

		$eSale = $resume($falsified);
		$this->assertOpen($eSale, 'reprise sans ticket');

		$this->assertEquals(200, $this->ticket($eMarketDevice, 2)['status'], 'l\'acte seul, après la reprise');
		$this->assertClosedBy($this->getAdmin(), $eSale, 'vente reprise');

	}

	/** L'acte d'une vente annulée depuis est reçu sans la fermer, et le gérant est prévenu une fois. */
	public function testTheActOnACanceledSaleRaisesOneAlert(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$this->assertTrue(SaleLib::updatePreparationStatus($eSale, Sale::CANCELED));

		$this->assertEquals([200, 200], [$this->ticket($eMarketDevice, 1)['status'], $this->ticket($eMarketDevice, 1)['status']]);
		$this->assertOpen($eSale, 'vente annulée');
		$this->assertEquals(1, MarketDeviceAlert::model()->whereMarket($eSaleMarket)->count(), 'une seule alerte');

	}

	/** La vente d'un autre poste : un seul original, retrouvé par celui qui l'a demandé et par lui seul. */
	public function testTheSaleOfAnotherDeviceHasOneOriginal(): void {

		[$eSaleMarket] = $this->openMarket();

		$eSale = $this->receive($eSaleMarket, 1);
		$eUser = $this->getSeller(self::SELLER);
		$tickets = $this->countTicketsSent($eSale);

		try {

			$ask = fn(string $ticketKey): array => $this->callAs($eUser, 'PATCH', 'marketSale/{id}/closeTicket', ['id' => $eSale['id']], ['ticketKey' => $ticketKey]);

			$first = $ask(self::TICKET_KEY);

			$this->assertEquals([200, 'original', $eSale['id'], $eSale['document'], TRUE], [$first['status'], $first['body']['ticket'] ?? NULL, $first['body']['id'] ?? NULL, $first['body']['document'] ?? NULL, $first['body']['closed'] ?? NULL], json_encode($first['body']));
			$this->assertClosedBy($eUser, $eSale, 'un vendeur sans poste');
			$this->assertEquals($tickets, $this->countTicketsSent($eSale), 'aucun e-mail ne part');

			$this->assertEquals($first['body'], $ask(self::TICKET_KEY)['body'], 'la même demande renvoyée reçoit la même réponse');
			$this->assertEquals('duplicate', $ask(self::TICKET_KEY_OTHER)['body']['ticket'], 'une autre impression');
			$this->assertEquals('duplicate', $this->closeTicket($eSale)['body']['ticket'], 'la même clé, d\'une autre personne');

			$eSaleOther = $this->receive($eSaleMarket, 2);
			$this->assertEquals('original', $this->closeTicket($eSaleOther)['body']['ticket'], 'une autre vente, sous une clé personnelle');
			$this->assertClosedBy($this->getAdmin(), $eSaleOther, 'sous une clé personnelle');
			$this->assertEquals('duplicate', $this->callAs($eUser, 'PATCH', 'marketSale/{id}/closeTicket', ['id' => $eSaleOther['id']], ['ticketKey' => self::TICKET_KEY])['body']['ticket'], 'la clé d\'une autre vente');

			$this->deleteTicketKeys($eSale);

			$this->assertEquals('duplicate', $ask(self::TICKET_KEY)['body']['ticket'], 'la clé de renvoi perdue ne rend pas un second original');

			// L'original rendu ne se retrouve pas sur une vente que son avoir annule depuis
			$this->assertTrue($this->send($eSaleMarket, $this->getCorrection(SaleLib::getById($eSaleOther['id']), 3))->exists(), 'l\'avoir entre');
			$this->assertRefused('ticket_corrected', 412, $this->closeTicket($eSaleOther), 'renvoi après l\'avoir');

		} finally {
			$this->deleteTicketKeys($eSale);
			$this->deleteTicketKeys($eSaleOther ?? $eSale);
		}

	}

	/** Les tickets partis par e-mail pour la vente. */
	private function countTicketsSent(Sale $eSale): int {

		return History::model()
			->whereSale($eSale)
			->whereEvent(Event::model()->select('id')->whereFqn('sale-ticket-sent')->get())
			->count();

	}

	public function testSalesWithoutATicket(): void {

		[$eSaleMarket] = $this->openMarket();

		$draft = $this->callApi('POST', 'marketSale', body: ['market' => $eSaleMarket['id']]);
		$this->assertEquals(201, $draft['status'], json_encode($draft['body']));

		$eSaleCanceled = $this->receive($eSaleMarket, 1);
		$this->assertTrue(SaleLib::updatePreparationStatus($eSaleCanceled, Sale::CANCELED));

		$eSale = $this->receive($eSaleMarket, 2);
		$eSaleCredit = $this->send($eSaleMarket, $this->getCorrection($eSale, 3));

		foreach([
			'une vente en cours' => ['accept_ticket', new Sale(['id' => $draft['body']['id']])],
			'une vente annulée' => ['accept_ticket', $eSaleCanceled],
			'un avoir' => ['accept_ticket', $eSaleCredit],
			'une vente que son avoir annule' => ['ticket_corrected', $eSale],
		] as $case => [$code, $eSaleRefused]) {

			$this->assertRefused($code, 412, $this->closeTicket($eSaleRefused), $case);
			$this->assertOpen($eSaleRefused, $case);

		}

		// Supprimée depuis que la demande l'a lue
		$fw = new \FailWatch();

		$this->assertEquals(NULL, MarketLib::closeTicket(new Sale(['id' => 2147483000]), $this->getAdmin()), 'une vente supprimée');
		$this->assertTrue($fw->has('Sale::marketTicket'), json_encode($fw->get()));
		$this->assertTrue(Sale::model()->inTransaction(), 'la transaction de l\'appelant n\'est pas défaite');

		foreach([NULL, '', 'abc', strtoupper(self::TICKET_KEY), self::TICKET_KEY.'0', self::TICKET_KEY."\n", 12, [self::TICKET_KEY]] as $ticketKey) {
			$this->assertRefused('Sale::ticketKey.check', 400, $this->callApi('PATCH', 'marketSale/{id}/closeTicket', body: ['ticketKey' => $ticketKey], get: ['id' => $eSale['id']]), var_export($ticketKey, TRUE));
		}

	}

}
?>
