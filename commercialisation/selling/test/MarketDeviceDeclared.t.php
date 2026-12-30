<?php
namespace selling;

/**
 * Le gérant devant une vente que le téléphone a déclarée sans pouvoir la sceller (chantier caisse, lot S2) : mise de
 * côté sans numéro, et sans poste quand le serveur n'en connait aucun, elle s'ajoute au marché ou en est laissée
 * hors comme toute mise de côté, se montre dans la liste des postes de caisse avec son motif, et entre dans
 * l'archive. Les routes de l'API sont éprouvées dans `MarketSaleUnsealed`.
 *
 * Lancement : dev/test package=selling file=MarketDeviceDeclared
 */
class MarketDeviceDeclaredTest extends MarketMobileFixtureTest {

	const KEY = '8d3f1a6c-2b9e-4c7d-a5f8-1e4b7c0d3a92';

	protected function openMarket(): Sale {
		return $this->createMarket(['preparationStatus' => Sale::SELLING]);
	}

	/** La vente déclarée, à 3 € réglée par le premier moyen de la caisse sauf `$more`, au nom de `$eUser`. */
	protected function declare(Sale $eSaleMarket, \user\User $eUser, array $more = []): MarketDeviceSetAside {

		$eItemParent = $this->getItemParent($eSaleMarket['id']);

		$fw = new \FailWatch();

		$eMarketDeviceSetAside = MarketLib::declareFromMarket($eSaleMarket, $more + [
			'key' => bin2hex(random_bytes(16)),
			'reason' => MarketDeviceSetAside::SERVICE_UNANSWERED,
			'soldAt' => \Clock::date().' 10:00:00',
			'discountPercent' => 0,
			'discountValue' => 0,
			'round' => FALSE,
			'items' => [[
				'parent' => $eItemParent['id'],
				'locked' => Item::PRICE,
				'number' => 10000,
				'unitPrice' => 30000,
				'unitPriceInitial' => NULL,
				'price' => 300,
				'packaging' => NULL,
			]],
			'payments' => [[
				'method' => $this->getMethod()['id'],
				'amount' => 300,
			]],
			'total' => 300,
		], $eUser);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		return $this->reload($eMarketDeviceSetAside);

	}

	protected function reload(MarketDeviceSetAside $e): MarketDeviceSetAside {

		return MarketDeviceSetAside::model()
			->select(MarketDeviceSetAside::getSelection() + ['market' => ['profile', 'preparationStatus']])
			->whereId($e)
			->get();

	}

	protected function resume(MarketDeviceSetAside $e): array {

		$fw = new \FailWatch();

		$eSale = MarketLib::resumeFromMarket(new MarketDeviceSetAside(['id' => $e['id']]), $this->getAdmin());

		return [$eSale, $fw];

	}

	/** Le gérant demande la reprise d'une vente qui ne se reprend pas : `$fails` et rien d'écrit. */
	protected function assertResumeRefused(MarketDeviceSetAside $e, array $fails, string $name): void {

		$status = $this->reload($e)['status'];

		[$eSale, $fw] = $this->resume($e);

		$this->assertEquals($fails, array_column($fw->get(), 1), $name.', et qui la poste quand même est refusé');
		$this->assertTrue($eSale->empty(), $name.' : aucune vente rendue');
		$this->assertEquals($status, $this->reload($e)['status'], $name.' : son état ne bouge pas');

	}

	/** Ce que le contrôle dit des mises de côté du marché : la structure du décor en porte d'autres, que la dev a laissées. */
	protected function controlSetAsides(Sale $eSaleMarket): array {

		$cMarketDeviceSetAside = MarketDeviceSetAside::model()
			->select(['id'])
			->whereMarket($eSaleMarket)
			->getCollection();

		return array_intersect_key(MarketDeviceSetAsideLib::controlSignatures($this->eStructure), array_flip($cMarketDeviceSetAside->getIds()));

	}

	/** Les lignes des ventes mises de côté de l'archive du jour, dans l'ordre de leur mise de côté, une colonne par clé. */
	protected function getArchived(): array {

		$output = ArchiveLib::getCsv(new Archive([
			'structure' => $this->eStructure,
			'from' => \Clock::date(),
			'to' => \Clock::date(),
		]));

		$rows = [];
		$columns = NULL;
		$inside = FALSE;

		foreach($output as $line) {

			if(count($line) === 1) {
				$inside = ($line[0] === '*** '.s("VENTES MISES DE CÔTÉ").' ***');
				$columns = NULL;
				continue;
			}

			if($inside === FALSE) {
				continue;
			}

			if($columns === NULL) {
				$columns = $line;
				continue;
			}

			$rows[] = array_combine($columns, $line);

		}

		$this->assertTrue($columns !== NULL, 'l\'archive porte la section des ventes mises de côté');

		return $rows;

	}

	protected function getResumed(Sale $eSale): Sale {

		return Sale::model()
			->select(['preparationStatus', 'paymentStatus', 'priceIncludingVat', 'marketDevice', 'marketSequence', 'marketSeal', 'marketSoldAt', 'createdBy'])
			->whereId($eSale)
			->get();

	}

	public function testResumeWithoutDevice(): void {

		$eSaleMarket = $this->openMarket();
		$eUserSeller = $this->getSeller(self::SELLER);

		$signatureLast = \securing\Signature::model()->getValue(new \Sql('MAX(id)')) ?? 0;

		$eMarketDeviceSetAside = $this->declare($eSaleMarket, $eUserSeller);

		$this->assertEquals([MarketDeviceSetAside::WAITING, NULL, TRUE], [$eMarketDeviceSetAside['status'], $eMarketDeviceSetAside['sequence'], $eMarketDeviceSetAside['marketDevice']->empty()], 'en attente, sans numéro ni poste');
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'aucune vente avant le gérant');
		$this->assertTrue($eMarketDeviceSetAside->acceptResume(), 'le gérant peut l\'ajouter au marché');

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertTrue($eSale->exists(), 'la vente est créée');

		$eSaleResumed = $this->getResumed($eSale);

		$this->assertEquals([Sale::DELIVERED, Sale::PAID, 3.0], [$eSaleResumed['preparationStatus'], $eSaleResumed['paymentStatus'], $eSaleResumed['priceIncludingVat']]);
		$this->assertTrue($eSaleResumed['marketDevice']->empty(), 'elle ne compte dans aucun poste');
		$this->assertEquals([NULL, NULL], [$eSaleResumed['marketSequence'], $eSaleResumed['marketSeal']], 'ni numéro ni sceau');
		$this->assertEquals(\Clock::date().' 10:00:00', $eSaleResumed['marketSoldAt'], 'l\'heure du téléphone');
		$this->assertEquals($eUserSeller['id'], $eSaleResumed['createdBy']['id'], 'au nom de qui l\'a déclarée');

		$eMarketDeviceSetAsideResumed = $this->reload($eMarketDeviceSetAside);

		$this->assertEquals([MarketDeviceSetAside::RESUMED, $eSale['id'], $this->getAdmin()['id']], [$eMarketDeviceSetAsideResumed['status'], $eMarketDeviceSetAsideResumed['sale']['id'], $eMarketDeviceSetAsideResumed['handledBy']['id']]);
		$this->assertEquals([], $this->controlSetAsides($eSaleMarket));
		$this->assertEquals([], $this->controlChain(\securing\Signature::MARKET_DEVICE_SET_ASIDE, $signatureLast), 'la chaîne des mises de côté tient');

		$this->assertResumeRefused($eMarketDeviceSetAside, ['MarketDeviceSetAside::handled'], 'une vente déjà ajoutée');
		$this->assertEquals(1, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'elle ne compte qu\'une fois');

	}

	public function testResumeWithDevice(): void {

		$eSaleMarket = $this->openMarket();

		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY);

		$eMarketDeviceSetAside = $this->declare($eSaleMarket, $this->getAdmin(), ['reason' => MarketDeviceSetAside::SECRET_MISSING, 'marketDevice' => $eMarketDevice['id']]);

		$this->assertEquals($eMarketDevice['id'], $eMarketDeviceSetAside['marketDevice']['id']);

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$eSaleResumed = $this->getResumed($eSale);

		$this->assertEquals($eMarketDevice['id'], $eSaleResumed['marketDevice']['id'], 'la vente porte le poste');
		$this->assertEquals(NULL, $eSaleResumed['marketSequence']);
		$this->assertTrue(MarketDeviceSetAsideLib::getBySale(SaleLib::getById($eSale['id']))->empty(), 'aucun numéro de suite à rendre à l\'archive');
		$this->assertEquals([], MarketDeviceSetAsideLib::getResumedByMarketDevice($eMarketDevice), 'le poste ne la compte pas parmi ses envois repris');

		// Le poste avance toujours par ses envois scellés
		$sent = $this->sendFromDevice($eSaleMarket, [
			'key' => self::KEY,
			'pending' => 0,
			'marketSequence' => 1,
			'marketChainHash' => NULL,
			'soldAt' => \Clock::date().' 10:10:00',
		]);

		$this->assertTrue($sent->exists(), 'la vente suivante du poste est reçue');
		$this->assertEquals([], $this->controlSetAsides($eSaleMarket));

	}

	public function testResumeRefusals(): void {

		$eSaleMarket = $this->openMarket();

		$eMarketDeviceSetAsideFree = $this->declare($eSaleMarket, $this->getAdmin(), ['payments' => [], 'total' => 0]);

		$this->assertFalse($eMarketDeviceSetAsideFree->acceptResume(), 'une vente sans règlement ne se propose pas à la reprise');
		$this->assertTrue($eMarketDeviceSetAsideFree->acceptDismiss(), 'elle se laisse hors du marché');

		$this->assertResumeRefused($eMarketDeviceSetAsideFree, ['MarketDeviceSetAside::resume'], 'une vente sans règlement');

		$eCustomer = $this->createCustomerIndividual();
		$eCustomer['structure'] = $this->eStructure;
		\payment\WalletLib::enable($eCustomer, 10.0);

		$eMarketDeviceSetAsideWallet = $this->declare($eSaleMarket, $this->getAdmin(), [
			'customer' => $eCustomer['id'],
			'payments' => [['method' => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET)['id'], 'amount' => 300]],
		]);

		$this->assertFalse($eMarketDeviceSetAsideWallet->acceptResume(), 'une vente réglée par la cagnotte ne se propose pas à la reprise');

		$this->assertResumeRefused($eMarketDeviceSetAsideWallet, ['MarketDeviceSetAside::resume'], 'une vente réglée par la cagnotte');
		$this->assertEquals(10.0, CustomerLib::getById($eCustomer['id'])['wallet'], 'la cagnotte n\'est pas débitée');

		$eMarketDeviceSetAsideTotal = $this->declare($eSaleMarket, $this->getAdmin(), ['total' => 5000]);

		$this->assertFalse($eMarketDeviceSetAsideTotal->acceptResume(), 'un total vu de 50 € pour 3 € réglés ne se propose pas à la reprise');
		$this->assertResumeRefused($eMarketDeviceSetAsideTotal, ['MarketDeviceSetAside::resume'], 'un total vu de 50 € pour 3 € réglés');

		// Le total que le gérant voit entre dans l'empreinte : ramené à ce qui est réglé hors du Lib, il ne rouvre pas la reprise
		MarketDeviceSetAside::model()->update($eMarketDeviceSetAsideTotal, ['content' => ['total' => 300] + $eMarketDeviceSetAsideTotal['content']]);

		$eMarketDeviceSetAsideTotal = $this->reload($eMarketDeviceSetAsideTotal);

		$this->assertTrue($eMarketDeviceSetAsideTotal->acceptResume(), 'retouché, le total ne s\'oppose plus aux règlements');
		$this->assertResumeRefused($eMarketDeviceSetAsideTotal, ['MarketDeviceSetAside::resume'], 'un total retouché hors du Lib');
		$this->assertEquals([$eMarketDeviceSetAsideTotal['id'] => 'content does not match sha256'], $this->controlSetAsides($eSaleMarket), 'et le contrôle ne voit que cette ligne');

		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'aucune vente');

	}

	/** Une déclaration attend que le marché vende : clôturé, elle ne s'y ajoute plus, et se laisse toujours hors du marché. */
	public function testResumeAfterClose(): void {

		$eSaleMarket = $this->openMarket();

		$eMarketDeviceSetAside = $this->declare($eSaleMarket, $this->getAdmin());

		$this->assertTrue($eMarketDeviceSetAside->acceptResume(), 'sur le marché qui vend');

		$close = $this->closeFromApi($eSaleMarket);
		$this->assertEquals(200, $close['status'], json_encode($close['body']));

		$eMarketDeviceSetAside = $this->reload($eMarketDeviceSetAside);

		$this->assertEquals(Sale::DELIVERED, $eMarketDeviceSetAside['market']['preparationStatus']);
		$this->assertFalse($eMarketDeviceSetAside->acceptResume(), 'sur un marché clôturé');
		$this->assertResumeRefused($eMarketDeviceSetAside, ['MarketDeviceSetAside::resume'], 'sur un marché clôturé');
		$this->assertTrue($eMarketDeviceSetAside->acceptDismiss(), 'elle se laisse hors du marché');
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'aucune vente');

	}

	/** La vente que l'appareil renvoie scellée après que sa déclaration a été laissée hors du marché ne se reprend pas. */
	public function testSealedAfterItsDeclarationIsNotResumed(): void {

		$eSaleMarket = $this->openMarket();
		$this->takeService($eSaleMarket, self::KEY);

		$key = bin2hex(random_bytes(16));

		$eMarketDeviceSetAside = $this->declare($eSaleMarket, $this->getAdmin(), ['key' => $key]);
		MarketDeviceSetAsideLib::dismiss($eMarketDeviceSetAside, $this->getAdmin());

		$input = $this->seal($eSaleMarket, [
			'key' => self::KEY,
			'pending' => 0,
			'marketSequence' => 1,
			'marketChainHash' => NULL,
			'soldAt' => \Clock::date().' 10:10:00',
		]);

		// Seule l'API lit la clé de la déclaration que la vente reprend
		$eSaleSent = MarketLib::createFromMarket($eSaleMarket, $input + ['unsealedKey' => $key], $this->getAdmin(), acceptDeviceEngaged: TRUE, acceptDeclared: TRUE);

		$this->assertFalse($eSaleSent->exists(), 'la vente scellée n\'entre pas au marché');

		$eMarketDeviceSetAsideSealed = $this->reload($eSaleSent['eMarketDeviceSetAside']);

		$this->assertEquals([MarketDeviceSetAside::UNSEALED_DONE, MarketDeviceSetAside::WAITING, Sale::SELLING], [$eMarketDeviceSetAsideSealed['reason'], $eMarketDeviceSetAsideSealed['status'], $eMarketDeviceSetAsideSealed['market']['preparationStatus']]);
		$this->assertFalse($eMarketDeviceSetAsideSealed->acceptResume(), 'une vente déjà jugée par sa déclaration');
		$this->assertResumeRefused($eMarketDeviceSetAsideSealed, ['MarketDeviceSetAside::resume'], 'une vente déjà jugée par sa déclaration');

	}

	public function testDismissWithoutDevice(): void {

		$eSaleMarket = $this->openMarket();

		// La donnée signée d'une mise de côté sans poste se lit sans lever, à la création comme à l'issue
		$warnings = [];

		set_error_handler(function(int $code, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		}, E_WARNING | E_NOTICE);

		try {

			$eMarketDeviceSetAside = $this->declare($eSaleMarket, $this->getSeller(self::SELLER));

			$fw = new \FailWatch();

			MarketDeviceSetAsideLib::dismiss($eMarketDeviceSetAside, $this->getAdmin());

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings);
		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$eMarketDeviceSetAsideDismissed = $this->reload($eMarketDeviceSetAside);

		$this->assertEquals([MarketDeviceSetAside::DISMISSED, TRUE, $this->getAdmin()['id']], [$eMarketDeviceSetAsideDismissed['status'], $eMarketDeviceSetAsideDismissed['sale']->empty(), $eMarketDeviceSetAsideDismissed['handledBy']['id']], 'laissée hors du marché, sans vente, au nom du gérant');
		$this->assertEquals([], $this->controlSetAsides($eSaleMarket));

		$this->assertResumeRefused($eMarketDeviceSetAside, ['MarketDeviceSetAside::handled'], 'laissée hors du marché');
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'aucune vente');

	}

	/**
	 * La liste des postes de caisse montre les trois ventes déclarées, la plus récente d'abord, avec leur motif, le total que
	 * le vendeur a vu et l'heure du poste que le serveur connait ; l'archive du jour les porte dans l'ordre de leur
	 * réception, puis dit celle que le gérant a ajoutée au marché.
	 */
	public function testScreenAndArchive(): void {

		$this->setClock(\Clock::date().' 09:12:00');

		$eSaleMarket = $this->openMarket();

		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY);

		$this->setClock(\Clock::date().' 11:00:00');

		$archivedBefore = count($this->getArchived());

		$eMarketDeviceSetAsideSecret = $this->declare($eSaleMarket, $this->getAdmin(), ['reason' => MarketDeviceSetAside::SECRET_MISSING, 'marketDevice' => $eMarketDevice['id'], 'total' => -200, 'payments' => []]);
		$eMarketDeviceSetAsideFree = $this->declare($eSaleMarket, $this->getAdmin(), ['payments' => [], 'total' => 0]);
		$eMarketDeviceSetAsidePaid = $this->declare($eSaleMarket, $this->getAdmin());

		$warnings = [];

		set_error_handler(function(int $code, string $message) use (&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		}, E_WARNING | E_NOTICE | E_USER_WARNING);

		try {

			$cMarketDeviceSetAside = MarketDeviceSetAsideLib::getWaitingByMarket($eSaleMarket);
			$screen = new MarketDeviceUi()->getSetAside($cMarketDeviceSetAside);

			$archived = $this->getArchived();

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'sans poste ni numéro, rien ne lève');

		$this->assertEquals([$eMarketDeviceSetAsidePaid['id'], $eMarketDeviceSetAsideFree['id'], $eMarketDeviceSetAsideSecret['id']], $cMarketDeviceSetAside->getColumn('id'), 'la plus récente d\'abord');
		$this->assertEquals([3.0, 0.0, -2.0], $cMarketDeviceSetAside->getColumn('amount'), 'le total que le vendeur a vu, d\'une vente sans règlement comme d\'une consigne rendue');

		$secret = s("Le téléphone ne reconnait plus son poste de caisse");
		$unanswered = s("Ouverture du poste jamais reçue");
		$resume = '/selling/marketDevice:doResume';
		$free = s("Une vente sans règlement ne peut pas être ajoutée au marché.");

		$this->assertEquals(1, preg_match('/<tbody>(.*)<\/tbody>/s', $screen, $body), 'la liste');
		$lines = array_slice(explode('<tr>', $body[1] ?? ''), 1);

		$this->assertEquals(3, count($lines), 'une ligne par vente');

		$expected = [
			[$unanswered, 3.0, TRUE, FALSE],
			[$unanswered, 0.0, FALSE, FALSE],
			[$secret, -2.0, FALSE, TRUE],
		];

		foreach($expected as $position => [$reason, $amount, $canResume, $hasDevice]) {

			$line = $lines[$position] ?? '';

			$this->assertEquals([$reason === $secret, $reason === $unanswered], [str_contains($line, encode($secret)), str_contains($line, encode($unanswered))], 'ligne '.$position.' : son motif');
			$this->assertTrue(str_contains($line, '<td class="text-end td-min-content">'.\util\TextUi::money($amount).'</td>'), 'ligne '.$position.' : son montant');
			$this->assertEquals([$canResume, $canResume === FALSE], [str_contains($line, $resume), str_contains($line, $free)], 'ligne '.$position.' : s\'ajoute au marché, ou dit pourquoi non');
			$this->assertTrue(str_contains($line, '/selling/marketDevice:doDismiss'), 'ligne '.$position.' : se laisse hors du marché');
			$this->assertEquals($hasDevice, str_contains($line, s("Poste ouvert à {time}", ['time' => '09:12'])), 'ligne '.$position.' : le poste que le serveur connait');

		}

		$this->assertEquals([
			[$eMarketDevice['id'], NULL, $secret, s("En attente"), NULL, \util\TextUi::csvNumber(-2.0)],
			[NULL, NULL, $unanswered, s("En attente"), NULL, \util\TextUi::csvNumber(0.0)],
			[NULL, NULL, $unanswered, s("En attente"), NULL, \util\TextUi::csvNumber(3.0)],
		], $this->getArchivedFacts($archived, $archivedBefore), 'l\'archive porte les trois, avec leur poste quand le serveur le connait');

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAsidePaid);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

		$this->assertEquals(
			[NULL, NULL, $unanswered, s("Ajoutée au marché"), ArchiveUi::getSaleReference(SaleLib::getById($eSale['id'])), \util\TextUi::csvNumber(3.0)],
			$this->getArchivedFacts($this->getArchived(), $archivedBefore)[2] ?? NULL,
			'ajoutée au marché, l\'archive nomme la vente'
		);

	}

	/** Les lignes que le test a ajoutées à l'archive, après les `$before` que la dev y a laissées. */
	protected function getArchivedFacts(array $rows, int $before): array {

		return array_map(fn(array $row): array => [
			$row[s("Numéro de caisse")],
			$row[s("Numéro de vente sur la caisse")],
			$row[s("Motif")],
			$row[s("État")],
			$row[s("Référence de la vente reprise")],
			$row[s("Montant TTC")],
		], array_slice($rows, $before));

	}

}
?>
