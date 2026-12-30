<?php
namespace selling;

/**
 * L'ordre des verrous d'un avoir de poste de caisse : il prend sa vente d'origine en première lecture de sa transaction,
 * avant le marché, et la clôture du marché, qui verrouille les ventes avant d'écrire le marché, l'attend sans le
 * croiser. Une lecture verrouillante sur les avoirs de l'origine poserait de plus un verrou d'intervalle sur l'index de
 * `duplicateOf`, que toutes les structures partagent.
 *
 * Rien de cela ne se voit dans un seul processus : le cas envoie son geste dans une transaction qu'il garde ouverte, un
 * `commit()` imbriqué ne rendant aucun verrou, lance l'autre geste dans un second processus, guette qu'il attende, puis
 * valide. Le décor est validé pour de bon, le second processus ne voyant rien de la transaction de `setUp()`, et retiré
 * dans un `finally`, comme `MarketDeviceChargeLock`.
 *
 * Lancement : dev/test package=selling file=MarketDeviceCorrectLock
 */
class MarketDeviceCorrectLockTest extends MarketDeviceCorrectFixtureTest {

	const CLOSED_BY_TEST = TRUE;

	// F2 et non F1, dont les transactions des autres tests tiennent le compteur de documents : chaque marché validé ici
	// les attendrait l'une après l'autre
	const STRUCTURE = \structure\FixtureLib::F2;

	const SOURCES = [\securing\Signature::SALE, \securing\Signature::MARKET_DEVICE, \securing\Signature::MARKET_DEVICE_SET_ASIDE];

	// Le temps qu'on laisse à une écriture avant d'y voir un verrou tenu
	const LOCK_TIMEOUT = 2;

	protected ?\TestProgram $program = NULL;

	/** Un marché qui vend, un poste ouvert et sa vente d'origine, validés pour de bon, puis le cas, puis leur retrait. */
	protected function runOnDecor(\Closure $case): void {

		$this->getTransactionModel()->closeTestTransaction();

		$this->lockDecor(fn() => $this->runOnLockedDecor($case));

	}

	protected function runOnLockedDecor(\Closure $case): void {

		$this->cleanKilledDecors();

		$market = NULL;

		$signatureLast = \securing\Signature::model()
			->sort(['id' => SORT_DESC])
			->getValue('id') ?? 0;

		try {

			$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING], $market);

			// Écrit sans le Lib : la prise de service signe, et le cas ne cherche pas à prouver la chaine du poste. Seul
			// compte ici un service ouvert, que build() n'aurait rien à refuser
			$eMarketDevice = new MarketDevice([
				'structure' => $this->eStructure,
				'market' => $eSaleMarket,
				'key' => self::KEY,
				'secret' => $this->getSecret(self::KEY),
				'user' => $this->getAdmin(),
			]);

			MarketDevice::model()->insert($eMarketDevice);

			$case($eSaleMarket, $this->receive($eSaleMarket, 1));

		} finally {

			$this->getTransactionModel()->closeTestTransaction();

			$this->program?->finish();

			if($market !== NULL) {
				$this->cleanDecor($market);
			}

			$this->cleanProducts();

		}

		$this->assertEquals(0, Sale::model()->whereId($market)->count(), 'le marché est retiré');
		$this->assertEquals(0, Sale::model()->whereMarketParent($market)->count(), 'ses ventes aussi');
		$this->assertEquals(0, MarketDevice::model()->whereMarket($market)->count(), 'et son poste');

		foreach(self::SOURCES as $source) {
			$this->assertEquals([], $this->controlChain($source, $signatureLast), 'la chaîne '.$source.' tient après le retrait du décor');
		}

	}

	/**
	 * Le décor d'un lancement tué avant la fin de son `finally` reste validé en base, et son poste, écrit sans le Lib, n'a
	 * pas de maillon : le contrôle de la chaîne des services de la structure le relève dans toutes les classes qui le
	 * lancent. Sous le verrou de `lockDecor()`, aucun lancement en cours ne tient ce poste : ce qui en reste se retire sans
	 * attendre.
	 */
	protected function cleanKilledDecors(): void {

		$cMarketDevice = MarketDevice::model()
			->select(['market'])
			->whereStructure($this->eStructure)
			->whereKey(self::KEY)
			->getCollection();

		foreach($cMarketDevice as $eMarketDevice) {
			$this->cleanDecor($eMarketDevice['market']['id']);
		}

	}

	/**
	 * Retirés par le modèle : ni une vente de poste, ni un marché, ni un poste, ni une mise de côté n'ont de suppression.
	 * Leurs maillons restent, comme en production : la chaîne d'une source ne fait que s'allonger, et en retirer un
	 * pendant qu'une autre session signe sur la même structure la romprait pour la suite.
	 */
	protected function cleanDecor(int $market): void {

		$sales = array_merge([$market], Sale::model()->whereMarketParent($market)->getColumn('id'));

		$cTask = \queue\Task::model()
			->select('id')
			->whereReference($this->eStructure['id'])
			->whereAction(\notification\NotificationLib::getAction(NotificationLib::MARKET_DEVICE_SET_ASIDE))
			->whereElement($market)
			->getCollection();

		foreach($cTask as $eTask) {
			\queue\TaskLib::delete($eTask);
		}

		MarketDeviceSetAside::model()->whereMarket($market)->delete();
		History::model()->whereSale('IN', $sales)->delete();
		Item::model()->whereSale('IN', $sales)->delete();
		\payment\Payment::model()->whereSale('IN', $sales)->delete();
		MarketDeviceAlert::model()->whereMarket($market)->delete();
		Sale::model()->whereId('IN', $sales)->delete();

		// En dernier : `cleanKilledDecors()` retrouve un décor par son poste
		MarketDevice::model()->whereMarket($market)->delete();

	}

	/** Le code du second processus, qui écrit d'abord sa connexion puis, à la fin, ses refus. */
	protected function start(string $code): int {

		$code = '\user\ConnectionLib::setOnline(\user\UserLib::getById('.(int)$this->getAdmin()['id'].'));
			fwrite(STDOUT, \selling\Sale::model()->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn()."\n");
			$fw = new \FailWatch();
			'.$code.'
			fwrite(STDOUT, implode(",", array_map(fn(array $fail) => $fail[0]."\\\\".$fail[1], $fw->get()))."\n");';

		$this->program = $this->startLime($code);

		$connection = (int)$this->program->readLine();

		$this->assertTrue($connection > 0, 'le second processus démarre');

		return $connection;

	}

	/** Lance `$code` dans un second processus et vérifie que la requête où il attend un verrou est celle que `$waiting` reconnait. */
	protected function startWaiting(string $code, string $waiting): void {

		$query = $this->waitBlockedQuery(Sale::model(), $this->start($code));

		$this->assertEquals(1, preg_match($waiting, (string)$query), 'le second processus attend : '.var_export($query, TRUE));

	}

	protected function stopWaiting(): array {

		['output' => $output, 'errors' => $errors] = $this->program->finish();

		return [trim($output), $errors];

	}

	/** Le code qui envoie `$input` depuis le second processus, par la route de l'appareil. */
	protected function getSendCode(Sale $eSaleMarket, array $input): string {
		return '\selling\MarketLib::sendFromMarketDevice(\selling\SaleLib::getById('.(int)$eSaleMarket['id'].'), '.var_export($this->seal($eSaleMarket, $input), TRUE).', \user\UserLib::getById('.(int)$this->getAdmin()['id'].'), new \selling\MarketDevice());';
	}

	/**
	 * La lecture verrouillante de l'origine par son id, reconnue sans être écrite : un verrou en clair se lirait comme
	 * pris à la main. C'est celle de l'avoir manuel, du ticket, et de l'avoir du poste, qui retrouve l'origine par son
	 * sceau avant sa transaction (lot G2i).
	 */
	protected function getOriginLockWaiting(Sale $eSale): string {
		return '/`sellingSale` AS `m1` WHERE .*`id` = '.(int)$eSale['id'].'\b.* LIMIT 1 FOR\sUPDATE$/s';
	}

	/**
	 * La clôture refuse un service ouvert : elle ne croise un avoir que rendu entre la lecture de l'avoir et sa transaction.
	 * Sans le Lib : seul l'état du service compte ici, dans la transaction que le cas garde ouverte, et le rendu signerait
	 * une déclaration de file que le cas n'éprouve pas.
	 */
	protected function returnDeviceInTransaction(Sale $eSaleMarket): void {

		MarketDevice::model()
			->whereMarket($eSaleMarket)
			->update(['status' => MarketDevice::RETURNED]);

	}

	protected function countCorrections(Sale $eSale): int {
		return Sale::model()->whereDuplicateOf($eSale)->count();
	}

	protected function countRefused(Sale $eSaleMarket): int {

		return MarketDeviceSetAside::model()
			->whereMarket($eSaleMarket)
			->whereReason(MarketDeviceSetAside::CORRECTION_REFUSED)
			->count();

	}

	/** Le marché reste libre tant que l'avoir attend l'origine : il ne tiendra le marché qu'une fois l'origine obtenue. */
	public function testCorrectionTakesTheOriginBeforeTheMarket(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			Sale::model()->lockForUpdate($eSale);

			$this->startWaiting($this->getSendCode($eSaleMarket, $this->getCorrection($eSale, 2)), $this->getOriginLockWaiting($eSale));

			Sale::model()->pdo()->exec('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_TIMEOUT);

			$failure = NULL;

			try {

				Sale::model()->lockForUpdate($eSaleMarket);
				MarketDevice::model()->select('id')->whereMarket($eSaleMarket)->getForUpdate();

			} catch(\Throwable $e) {
				$failure = get_class($e).' '.$e->getMessage();
				Sale::model()->rollBack();
			}

			Sale::model()->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 50');

			if(Sale::model()->inTransaction()) {
				Sale::model()->commit();
			}

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals(NULL, $failure, 'ni le marché ni le poste ne sont tenus pendant que l\'avoir attend');
			$this->assertEquals('', $fails.$errors, 'l\'avoir passe une fois l\'origine rendue');
			$this->assertEquals(1, $this->countCorrections($eSale), 'il est reçu');

		});

	}

	/** L'avoir d'abord : il tient l'origine, la clôture qui balaie les ventes du marché l'attend, puis passe. */
	public function testCloseWaitsForTheCorrection(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$eSaleCredit = $this->send($eSaleMarket, $this->getCorrection($eSale, 2));

			$this->assertTrue($eSaleCredit->notEmpty() and $eSaleCredit->exists(), 'l\'avoir est reçu');

			$this->returnDeviceInTransaction($eSaleMarket);

			$this->startWaiting('\selling\MarketLib::close(\selling\SaleLib::getById('.(int)$eSaleMarket['id'].'), []);', '/`marketParent` = '.(int)$eSaleMarket['id'].'.*FOR\sUPDATE$/s');

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('', $fails.$errors, 'la clôture passe une fois l\'avoir validé');
			$this->assertEquals(Sale::DELIVERED, Sale::model()->whereId($eSaleMarket)->getValue('preparationStatus'), 'le marché est clos');
			$this->assertEquals(1, $this->countCorrections($eSale), 'l\'avoir y est');

		});

	}

	/** La clôture d'abord : l'avoir attend l'origine, puis la juge sur un marché clos, et se met de côté sans interblocage. */
	public function testCorrectionWaitsForTheClose(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$this->returnDeviceInTransaction($eSaleMarket);

			$fw = new \FailWatch();

			MarketLib::close(SaleLib::getById($eSaleMarket['id']), []);

			$this->assertTrue($fw->ok(), 'la clôture passe : '.json_encode($fw->get()));

			$this->startWaiting($this->getSendCode($eSaleMarket, $this->getCorrection($eSale, 2)), $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('', $fails.$errors, 'aucune exception, l\'interblocage compris');
			$this->assertEquals(0, $this->countCorrections($eSale), 'l\'avoir n\'entre pas dans un marché clos');
			$this->assertEquals(1, $this->countRefused($eSaleMarket), 'il est mis de côté');

		});

	}

	/** Deux avoirs pour la même origine : le second attend le verrou, puis voit le premier en lecture simple. */
	public function testSecondCorrectionSeesTheFirstWhileItWaits(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$this->send($eSaleMarket, $this->getCorrection($eSale, 2));

			$this->startWaiting($this->getSendCode($eSaleMarket, $this->getCorrection($eSale, 3)), $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('', $fails.$errors, 'aucune exception');
			$this->assertEquals(1, $this->countCorrections($eSale), 'un seul avoir');
			$this->assertEquals(1, $this->countRefused($eSaleMarket), 'le second est mis de côté');

		});

	}

	/** L'avoir manuel d'abord : il tient l'origine, l'avoir du poste l'attend, le voit, et se met de côté. */
	public function testCorrectionWaitsForTheManualCreditNote(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$fw = new \FailWatch();

			SaleLib::creditNote(SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0)));

			$this->assertTrue($fw->ok(), 'l\'avoir manuel passe : '.json_encode($fw->get()));

			$this->startWaiting($this->getSendCode($eSaleMarket, $this->getCorrection($eSale, 2)), $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('', $fails.$errors, 'aucune exception');
			$this->assertEquals(1, $this->countCorrections($eSale), 'un seul avoir');
			$this->assertEquals(1, $this->countRefused($eSaleMarket), 'celui du poste est mis de côté');

		});

	}

	/** L'avoir du poste d'abord : l'avoir manuel l'attend sur l'origine, le voit, et se refuse. */
	public function testManualCreditNoteWaitsForTheCorrection(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$this->send($eSaleMarket, $this->getCorrection($eSale, 2));

			$this->startWaiting('$eSale = \selling\SaleLib::getById('.(int)$eSale['id'].');
				\selling\SaleLib::creditNote(\selling\SaleLib::buildCreditNote($eSale, '.var_export($this->getCreditNoteInput($eSale, 3.0), TRUE).'));', $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('selling\\Sale::creditNote.exists', $fails, 'le second avoir est refusé '.$errors);
			$this->assertEquals(1, $this->countCorrections($eSale), 'un seul avoir');

		});

	}

	/** L'avoir d'abord : le ticket l'attend sur l'origine, le voit, et ne ferme rien. */
	public function testTicketWaitsForTheCorrection(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$this->send($eSaleMarket, $this->getCorrection($eSale, 2));

			$this->startWaiting('\selling\MarketLib::closeTicket(\selling\SaleLib::getById('.(int)$eSale['id'].'));', $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('selling\\Sale::marketCorrected', $fails, 'le ticket est refusé '.$errors);
			$this->assertFalse(Sale::model()->whereId($eSale)->getValue('closed'), 'la vente ne se ferme pas');

		});

	}

	/** Le ticket d'abord : l'avoir l'attend sur l'origine, la trouve fermée, et l'annule quand même, la vente restant fermée (décidé le 2026-11-06). */
	public function testCorrectionWaitsForTheTicket(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			Sale::model()->beginTransaction();

			$this->assertEquals(MarketLib::TICKET_ORIGINAL, MarketLib::closeTicket($eSale), 'le ticket ferme');

			$this->startWaiting($this->getSendCode($eSaleMarket, $this->getCorrection($eSale, 2)), $this->getOriginLockWaiting($eSale));

			Sale::model()->commit();

			[$fails, $errors] = $this->stopWaiting();

			$this->assertEquals('', $fails.$errors, 'aucune exception');
			$this->assertEquals(1, $this->countCorrections($eSale), 'l\'avoir annule la vente fermée');
			$this->assertEquals(0, $this->countRefused($eSaleMarket), 'rien n\'est mis de côté');
			$this->assertTrue(Sale::model()->whereId($eSale)->getValue('closed'), 'la vente reste fermée');

		});

	}

	/**
	 * L'avoir en cours ne pose aucun verrou d'intervalle sur l'index de `duplicateOf` : une écriture de ce même index, sur
	 * une ligne d'une autre structure, passe sans attendre. L'autre structure n'existe pas : seule compte la position
	 * de la ligne dans l'index.
	 */
	public function testCorrectionLeavesNoGapLockOnTheOtherStructures(): void {

		$this->runOnDecor(function(Sale $eSaleMarket, Sale $eSale) {

			// Sans le Lib : la ligne ne sert qu'à occuper une position dans l'index, build() n'y vérifierait rien
			$eSaleOther = new Sale([
				'structure' => new \structure\Structure(['id' => 999999999]),
				'customer' => new Customer(),
				'marketParent' => $eSaleMarket,
				'profile' => Sale::SALE,
				'type' => Customer::PRIVATE,
				'taxes' => Sale::INCLUDING,
				'hasVat' => FALSE,
				'deliveredAt' => \Clock::date(),
			]);

			$this->inStructure($eSaleOther['structure'], fn() => Sale::model()->insert($eSaleOther));

			Sale::model()->beginTransaction();

			$eSaleCredit = $this->send($eSaleMarket, $this->getCorrection($eSale, 2));

			$this->assertTrue($eSaleCredit->notEmpty() and $eSaleCredit->exists(), 'l\'avoir est reçu');

			$this->start('\selling\Sale::model()->pdo()->exec("SET SESSION innodb_lock_wait_timeout = '.self::LOCK_TIMEOUT.'");
				\selling\Sale::model()->beginTransaction();
				try {
					\selling\Sale::model()->update(new \selling\Sale(["id" => '.(int)$eSaleOther['id'].']), ["duplicateOf" => new \selling\Sale(["id" => '.(int)$eSale['id'].'])]);
					fwrite(STDOUT, "libre\n");
				} catch(\Throwable $e) {
					fwrite(STDOUT, "tenu ".$e->getMessage()."\n");
				}
				\selling\Sale::model()->rollBack();');

			[$output, $errors] = $this->stopWaiting();

			Sale::model()->commit();

			$this->assertEquals('libre', $output, 'l\'index reste libre '.$errors);

		});

	}

	/**
	 * Deux envois de la caisse mobile par `POST marketSale`, chacun dans son processus, tous deux arrêtés sur la ligne
	 * que `$lock` tient ici et que `$waiting` reconnait, puis relâchés ensemble. Rend leurs réponses.
	 */
	private function sendTogether(array $bodies, \Closure $lock, string $waiting): array {

		$responses = $this->callTogether(array_map(fn(array $body): array => ['POST', 'marketSale', [], $body], $bodies), $lock, $waiting);
		$verdicts = array_map(fn(array $response): array => [$response['status'], $response['body']['setAside']['reason'] ?? NULL], $responses);

		sort($verdicts);

		return $verdicts;

	}

	/** Comme sendTogether(), pour des appels de toute route, `[méthode, route, get, corps]`. Rend leurs réponses, dans l'ordre des appels. */
	private function callTogether(array $calls, \Closure $lock, string $waiting): array {

		Sale::model()->beginTransaction();

		$lock();

		$programs = array_map(fn(array $call): \TestProgram => $this->startLime('new \selling\MarketDeviceCorrectApiTest()->callFromProgram('.(int)$this->eStructure['id'].', '.(int)$this->getAdmin()['id'].', ...'.var_export($call, TRUE).');'), $calls);

		foreach($programs as $program) {

			$isExpected = fn(string $query): bool => (preg_match($waiting, $query) === 1);
			$query = $this->waitBlockedQuery(Sale::model(), (int)$program->readLine(), isExpected: $isExpected);

			$this->assertTrue($query !== NULL and $isExpected($query), 'chaque envoi attend : '.var_export($query, TRUE));

		}

		Sale::model()->commit();

		$responses = [];

		foreach($programs as $program) {

			$response = json_decode((string)$program->readLine(), TRUE);
			$result = $program->finish();

			$this->assertEquals([0, ''], [$result['code'], $result['errors']], json_encode($response));

			$responses[] = $response;

		}

		return $responses;

	}

	/** Le corps scellé d'un envoi de la caisse mobile. */
	private function getApiBody(Sale $eSaleMarket, array $input): array {
		return ['market' => $eSaleMarket['id']] + $this->seal($eSaleMarket, $input);
	}

	/** Un second poste ouvert sur le marché, écrit sans le Lib comme celui du décor. */
	private function createDeviceOther(Sale $eSaleMarket): void {

		$eMarketDevice = new MarketDevice([
			'structure' => $this->eStructure,
			'market' => $eSaleMarket,
			'key' => self::KEY_OTHER,
			'secret' => $this->getSecret(self::KEY_OTHER),
			'user' => $this->getAdmin(),
		]);

		MarketDevice::model()->insert($eMarketDevice);

	}

	/** Le journal des envois de l'API, écrit pour de bon par les seconds processus. */
	private function runOnApiDecor(\Closure $case): void {

		$logLast = \api\Log::model()->sort(['id' => SORT_DESC])->getValue('id') ?? 0;

		try {
			$this->runOnDecor($case);
		} finally {

			$cLog = \api\Log::model()
				->select('id')
				->whereReference($this->eStructure['id'])
				->whereId('>', $logLast)
				->whereRoute('IN', ['marketSale', 'marketSale/{id}/closeTicket', 'marketDevice/{id}/ticket', 'marketDevice/{id}/replacePayment'])
				->getCollection();

			foreach($cLog as $eLog) {
				\api\LogLib::delete($eLog);
			}

		}

	}

	/** Deux postes annulent la même vente au même moment, par l'API : un avoir entre, l'autre est mis de côté. */
	public function testTwoDevicesReverseTheSameSaleByTheApi(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			$this->createDeviceOther($eSaleMarket);

			$responses = $this->sendTogether([
				$this->getApiBody($eSaleMarket, $this->getCorrection($eSale, 2)),
				$this->getApiBody($eSaleMarket, $this->getCorrection($eSale, 1, ['key' => self::KEY_OTHER])),
			], fn() => Sale::model()->lockForUpdate($eSale), $this->getOriginLockWaiting($eSale));

			$this->assertEquals([[201, NULL], [202, MarketDeviceSetAside::CORRECTION_REFUSED]], $responses, 'un seul avoir');
			$this->assertEquals([1, 1], [$this->countCorrections($eSale), $this->countRefused($eSaleMarket)], 'en base aussi');

		});

	}

	/** Le même avoir envoyé deux fois au même moment, comme après une coupure : un seul est écrit, et les deux envois l'apprennent. */
	public function testSameCreditNoteSentTwiceByTheApi(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			$body = $this->getApiBody($eSaleMarket, $this->getCorrection($eSale, 2));

			$responses = $this->sendTogether([$body, $body], fn() => Sale::model()->lockForUpdate($eSale), $this->getOriginLockWaiting($eSale));

			$this->assertEquals([[200, NULL], [201, NULL]], $responses, 'le second envoi rend l\'avoir du premier');
			$this->assertEquals([1, 0], [$this->countCorrections($eSale), $this->countRefused($eSaleMarket)], 'un avoir, rien de côté');

		});

	}

	/** Un avoir manuel tient l'origine pendant que la caisse mobile envoie le sien : celui-ci le voit, et se met de côté. */
	public function testApiCorrectionWaitsForTheManualCreditNote(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			$body = $this->getApiBody($eSaleMarket, $this->getCorrection($eSale, 2));

			$responses = $this->sendTogether([$body], fn() => SaleLib::creditNote(SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0))), $this->getOriginLockWaiting($eSale));

			$this->assertEquals([[202, MarketDeviceSetAside::CORRECTION_REFUSED]], $responses);
			$this->assertEquals(1, $this->countCorrections($eSale), 'l\'avoir manuel, seul');

		});

	}

	private function getTicketCall(Sale $eSale, string $ticketKey): array {
		return ['PATCH', 'marketSale/{id}/closeTicket', ['id' => $eSale['id']], ['ticketKey' => $ticketKey]];
	}

	private function deleteTicketKeys(Sale $eSale): void {

		foreach([MarketMobileTicketApiTest::TICKET_KEY, MarketMobileTicketApiTest::TICKET_KEY_OTHER] as $ticketKey) {
			\Cache::redis()->delete('selling-market-ticket-original-'.$eSale['id'].'-'.$this->getAdmin()['id'].'-'.$ticketKey);
		}

	}

	/** Deux appareils impriment la même vente au même moment : un original, un duplicata. */
	public function testTwoDevicesPrintTheSameSale(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			try {

				$responses = $this->callTogether([
					$this->getTicketCall($eSale, MarketMobileTicketApiTest::TICKET_KEY),
					$this->getTicketCall($eSale, MarketMobileTicketApiTest::TICKET_KEY_OTHER),
				], fn() => Sale::model()->lockForUpdate($eSale), $this->getOriginLockWaiting($eSale));

				$tickets = array_map(fn(array $response): array => [$response['status'], $response['body']['ticket'] ?? NULL], $responses);
				sort($tickets);

				$this->assertEquals([[200, 'duplicate'], [200, 'original']], $tickets, json_encode($responses));

			} finally {
				$this->deleteTicketKeys($eSale);
			}

		});

	}

	/** Le même acte de poste envoyé deux fois au même moment : les deux sont pris, et la vente se ferme une fois. */
	public function testSameTicketSentTwiceByTheApi(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			$eMarketDevice = MarketDeviceLib::getByKey($eSaleMarket, self::KEY);
			$call = ['PATCH', 'marketDevice/{id}/ticket', ['id' => $eMarketDevice['id']], ['sequence' => 1, 'ticketSeal' => MarketDeviceLib::sealTicket($this->getSecret(self::KEY), $eMarketDevice, 1)]];

			$responses = $this->callTogether([$call, $call], fn() => Sale::model()->lockForUpdate($eSale), $this->getOriginLockWaiting($eSale));

			$this->assertEquals([200, 200], array_column($responses, 'status'), json_encode($responses));
			$this->assertEquals($responses[0]['body'], $responses[1]['body'], 'la même réponse');
			$this->assertTrue(Sale::model()->whereId($eSale)->getValue('closed'), 'la vente est fermée');
			$this->assertEquals(0, MarketDeviceAlert::model()->whereMarket($eSaleMarket)->count(), 'sans alerte');

		});

	}

	/**
	 * La vente change pendant que la demande de ticket, qui l'a lue terminée, attend son verrou : annulée ou couverte par un
	 * avoir, elle ne se ferme pas.
	 */
	public function testTicketJudgesTheSaleUnderTheLock(): void {

		foreach([
			'accept_ticket' => fn(Sale $eSale) => Sale::model()->update($eSale, ['preparationStatus' => Sale::CANCELED]),
			'ticket_corrected' => fn(Sale $eSale) => SaleLib::creditNote(SaleLib::buildCreditNote($eSale, $this->getCreditNoteInput($eSale, 3.0))),
		] as $code => $change) {

			$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) use($code, $change) {

				[$response] = $this->callTogether([$this->getTicketCall($eSale, MarketMobileTicketApiTest::TICKET_KEY)], fn() => $change($eSale), $this->getOriginLockWaiting($eSale));

				$this->assertRefused($code, 412, $response, json_encode($response));
				$this->assertFalse(Sale::model()->whereId($eSale)->getValue('closed'), $code.' : la vente ne se ferme pas');

			});

		}

	}

	/** Le mode de règlement que l'appareil remplace pendant que le ticket sort ne change plus. */
	public function testReplacementWaitsForTheTicket(): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) {

			$eMarketDevice = MarketDeviceLib::getByKey($eSaleMarket, self::KEY);
			$from = $this->getMethodByFqn(\payment\MethodLib::CASH)['id'];
			$to = $this->getMethodByFqn(\payment\MethodLib::CHECK)['id'];
			$replacedAt = \Clock::date().' 09:05:00';

			[$response] = $this->callTogether([['PATCH', 'marketDevice/{id}/replacePayment', ['id' => $eMarketDevice['id']], [
				'sequence' => 1, 'from' => $from, 'to' => $to, 'replacedAt' => $replacedAt,
				'replaceSeal' => MarketDeviceLib::sealReplace($this->getSecret(self::KEY), $eMarketDevice, 1, $from, $to, $replacedAt),
			]]], fn() => MarketLib::closeTicket($eSale), '/`id` = '.(int)$eSale['id'].'\b.*FOR\sUPDATE$/s');

			$this->assertRefused('replace_closed', 412, $response, json_encode($response));
			$this->assertEquals($from, \payment\Payment::model()->whereSale($eSale)->getValue('method')['id'], 'le règlement garde son mode');

		});

	}

	/** Un client dont la cagnotte s'ouvre avec `$balance`, validé pour de bon le temps du cas, puis retiré avec ses ventes. */
	private function runOnApiWallet(float $balance, \Closure $case): void {

		$this->runOnApiDecor(function(Sale $eSaleMarket, Sale $eSale) use($balance, $case) {

			$eCustomer = $this->createCustomerIndividual();
			$eCustomer['structure'] = $this->eStructure;

			try {

				\payment\WalletLib::enable($eCustomer, $balance);

				$case($eSaleMarket, $eSale, $eCustomer);

			} finally {

				$this->getTransactionModel()->closeTestTransaction();
				$this->stopPrograms();

				// La fiche et ses mouvements se retirent par le modèle, une fois ses ventes parties avec le marché
				$this->cleanDecor($eSaleMarket['id']);
				\payment\Wallet::model()->whereCustomer($eCustomer)->delete();
				Customer::model()->whereId($eCustomer)->delete();

			}

		});

	}

	private function getInputWallet(Customer $eCustomer): array {

		return [
			'customer' => $eCustomer['id'],
			'payments' => [['method' => $this->getMethodByFqn(\payment\MethodLib::WALLET)['id'], 'amount' => 300]],
		];

	}

	/** Deux ventes neuves réglées par la même cagnotte, de deux postes : chaque débit part du solde que l'autre a laissé. */
	public function testTwoReplacementsDebitTheSameWalletByTheApi(): void {

		$this->runOnApiWallet(5.0, function(Sale $eSaleMarket, Sale $eSale, Customer $eCustomer) {

			$this->createDeviceOther($eSaleMarket);

			$eSaleOther = $this->receive($eSaleMarket, 1, ['key' => self::KEY_OTHER]);

			$bodies = [];

			foreach([self::KEY => $eSale, self::KEY_OTHER => $eSaleOther] as $key => $eSaleOrigin) {

				$correction = $this->getCorrection($eSaleOrigin, 2, ['key' => $key]);

				$this->assertTrue($this->send($eSaleMarket, $correction)->exists(), 'l\'avoir entre');

				$bodies[] = $this->getApiBody($eSaleMarket, $this->getInput(3, $this->getInputWallet($eCustomer) + [
					'key' => $key,
					'soldAt' => \Clock::date().' 09:32:00',
					'creditNote' => ['sequence' => 2, 'seal' => $this->seal($eSaleMarket, $correction)['marketSeal']],
				]));

			}

			// Le premier arrivé tient le compteur de documents et attend la fiche, l'autre attend le compteur
			$responses = $this->sendTogether($bodies, fn() => Customer::model()->lockForUpdate($eCustomer), '/`sellingCustomer` .*FOR\sUPDATE$|`documentSales` = documentSales/s');

			$this->assertEquals([[201, NULL], [201, NULL]], $responses, 'les deux ventes entrent');
			$this->assertEquals(-1.0, Customer::model()->whereId($eCustomer)->getValue('wallet'), '5 € moins deux fois 3 €');

		});

	}

	/**
	 * La cagnotte se désactive pendant que l'envoi, qui l'a lue ouverte, attend la fiche : la vente et l'avoir la relisent
	 * sous le verrou, et partent de côté sans la rouvrir.
	 */
	public function testWalletDisabledWhileTheApiSends(): void {

		$this->runOnApiWallet(3.0, function(Sale $eSaleMarket, Sale $eSale, Customer $eCustomer) {

			$eSaleWallet = $this->receive($eSaleMarket, 2, $this->getInputWallet($eCustomer));

			$cases = [
				MarketDeviceSetAside::CORRECTION_REFUSED => $this->getCorrection($eSaleWallet, 3),
				MarketDeviceSetAside::WALLET_REFUSED => $this->getInput(4, $this->getInputWallet($eCustomer)),
			];

			foreach($cases as $reason => $input) {

				Customer::model()->whereId($eCustomer)->update(['wallet' => 0.0]);

				$movements = \payment\Wallet::model()->whereCustomer($eCustomer)->count();

				$responses = $this->sendTogether([$this->getApiBody($eSaleMarket, $input)], fn() => Customer::model()->whereId($eCustomer)->update(['wallet' => NULL]), '/`sellingCustomer` .*FOR\sUPDATE$/s');

				$this->assertEquals([[202, $reason]], $responses);
				$this->assertEquals([NULL, $movements], [Customer::model()->whereId($eCustomer)->getValue('wallet'), \payment\Wallet::model()->whereCustomer($eCustomer)->count()], $reason.' : la cagnotte reste fermée');

			}

		});

	}

}
?>
