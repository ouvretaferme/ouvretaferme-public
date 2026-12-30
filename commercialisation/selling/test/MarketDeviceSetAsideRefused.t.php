<?php
namespace selling;

/**
 * La mise de côté, par son vendeur, d'une vente que le serveur a refusée et que l'appareil garde (chantier caisse, lot L4a).
 * `doSetAsideRefused` reçoit le corps de l'envoi refusé, tel quel, et le met de côté sous REFUSED après ce que
 * l'envoi exige, dans le même ordre : le service, son secret, son preneur, le sceau, la vente déjà reçue, la mise de
 * côté déjà gardée. Le gérant reprend la vente quand le marché vend, ou l'écarte.
 *
 * La vente refusée vient ici d'un marché ni en vente ni fini, le refus que ce geste vise. Les routes sont jouées par
 * le routeur, au nom du compte posé en ligne, avec la vente en json dans le champ `sale`, comme l'appareil la poste.
 *
 * Lancement : dev/test package=selling file=MarketDeviceSetAsideRefused
 */
class MarketDeviceSetAsideRefusedTest extends MarketDeviceFixtureTest {

	const KEY = '8f3b6d21-4c7a-4e9b-a1d5-2e6f8c0b4a97';
	const KEY_UNKNOWN = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
	const KEY_UNSEALED = '2b3c4d5e-6f7a-4b8c-9d0e-1f2a3b4c5d6e';
	const KEY_OTHER = '3c4d5e6f-7a8b-4c9d-8e0f-2a3b4c5d6e7f';

	const SELLER = 'decor.f1.planning@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new SaleModel();
	}

	protected function getInput(int $sequence, array $input = []): array {

		return $input + [
			'key' => self::KEY,
			'pending' => 0,
			'marketSequence' => $sequence,
			'marketChainHash' => NULL,
			'soldAt' => \Clock::date().' 09:30:00',
		];

	}

	/** Un marché qui a vendu, le service de l'appareil pris, puis revenu à un état où il ne vend pas encore. */
	protected function openRefusingMarket(): array {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY);

		$this->setPreparationStatus($eSaleMarket, Sale::CONFIRMED);

		return [$eSaleMarket, $eMarketDevice];

	}

	protected function setPreparationStatus(Sale $eSaleMarket, string $preparationStatus): void {

		// Sans SaleLib::update() : le test pose directement l'état qu'il éprouve, un marché ni en vente ni fini, sans
		// rejouer les gestes qui y mènent, que d'autres paquets éprouvent
		Sale::model()->update($eSaleMarket, ['preparationStatus' => $preparationStatus]);

	}

	/** `$route` postée comme l'appareil la poste, et rendue par sa vue, sous la forme que l'appareil reçoit. */
	protected function post(string $route, Sale $eSaleMarket, array $sale, \user\User $eUser = new \user\User()): array {

		$action = $this->executePage($route, [
			'market' => $eSaleMarket['id'],
			'sale' => json_encode($sale),
		], $eUser->empty() ? $this->getAdmin() : $eUser);

		$this->assertTrue($action instanceof \ViewAction, $route.' rend toujours sa réponse : '.get_class($action));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		require_once \Package::getFileFromUri('selling/marketDevice', 'view');

		$view = \View::get($route, $action);
		$template = new \AjaxTemplate();

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		$output = $template->pushInstructions()->getOutput();

		return [
			'verdict' => $output['verdict'],
			'sale' => $output['sale'],
			'service' => $output['service'],
			'shown' => ($data->fw === NULL) ? [] : array_column($data->fw->get(), 1),
		];

	}

	/** Les refus que `$write` pose, sans la réponse de la route, qui ne nomme pas ceux qu'elle montre dans l'écran de la vente. */
	protected function getFails(\Closure $write): array {

		$fw = new \FailWatch();

		$write();

		return array_column($fw->get(), 1);

	}

	protected function getSetAsides(Sale $eSaleMarket): \Collection {

		return MarketDeviceSetAside::model()
			->select(MarketDeviceSetAside::getSelection())
			->whereMarket($eSaleMarket)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** Ce que le contrôle dit des mises de côté du marché : la structure du décor en porte d'autres, que la dev a laissées. */
	protected function controlSetAsides(Sale $eSaleMarket): array {
		return array_intersect_key(MarketDeviceSetAsideLib::controlSignatures($this->eStructure), array_flip($this->getSetAsides($eSaleMarket)->getIds()));
	}

	/** Un vendeur qui n'est pas celui qui met de côté : le membre du planning, à qui le test donne un rôle qui vend sans gérer. */
	protected function createSeller(): \user\User {

		$eUser = \user\UserLib::getByEmail(self::SELLER);

		$eMember = \structure\Member::model()
			->select(['id'])
			->whereUser($eUser)
			->whereStructure($this->eStructure)
			->get();

		$this->assertTrue($eMember->notEmpty(), self::SELLER.' est membre de la structure du décor');

		$eRole = \structure\Role::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereAdmin(FALSE)
			->whereSelling(TRUE)
			->get();

		$this->assertTrue($eRole->notEmpty(), 'la structure du décor a un rôle qui vend sans gérer');

		// Sans MemberLib::update() : l'adhésion change sans l'historique ni les notifications de l'équipe
		\structure\Member::model()->update($eMember, ['role' => $eRole]);

		return $eUser;

	}

	protected function getSequence(MarketDevice $eMarketDevice): int {

		return MarketDevice::model()
			->whereId($eMarketDevice)
			->getValue('sequence');

	}

	protected function resume(MarketDeviceSetAside $e): array {

		$fw = new \FailWatch();

		$eSale = MarketLib::resumeFromMarket(new MarketDeviceSetAside(['id' => $e['id']]), \user\ConnectionLib::getOnline());

		return [$eSale, $fw];

	}

	/**
	 * Refusée à l'envoi, la vente se met de côté une fois : la mise de côté REFUSED attend le gérant, au nom du vendeur,
	 * signée ; la séquence avance, et le poste, qui ne se rendait plus à ce numéro, se rend de nouveau depuis l'appareil.
	 * La même demande renvoyée rend la même ligne.
	 */
	public function testRefusedSaleIsSetAsideOnce(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openRefusingMarket();

		$signatureLast = \securing\Signature::model()->getValue(new \Sql('MAX(id)')) ?? 0;

		$input = $this->seal($eSaleMarket, $this->getInput(1));

		$response = $this->post('doSend', $eSaleMarket, $input);

		$this->assertEquals('show', $response['verdict'], json_encode($response));
		$this->assertEquals(['Sale::canNotSell'], $response['shown']);
		$this->assertEquals(0, $this->getSequence($eMarketDevice), 'un refus n\'avance pas la séquence');
		$this->assertEquals(0, $this->getSetAsides($eSaleMarket)->count(), 'un refus ne met rien de côté de lui-même');
		$this->assertEquals(
			['MarketDevice::pending.notEmpty'],
			$this->getFails(fn() => MarketDeviceLib::returnService($eMarketDevice, ['sequence' => 1, 'pending' => 0], $eMarketDevice['user'])),
			'le poste ne se rend pas tant que la vente refusée manque'
		);

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $input);

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));
		$this->assertEquals(NULL, $response['sale']);
		$this->assertEquals(1, $response['service']['sequence'] ?? NULL, 'le service relu porte la séquence avancée');

		$cMarketDeviceSetAside = $this->getSetAsides($eSaleMarket);

		$this->assertEquals(1, $cMarketDeviceSetAside->count());

		$eMarketDeviceSetAside = $cMarketDeviceSetAside->first();

		$this->assertEquals(MarketDeviceSetAside::REFUSED, $eMarketDeviceSetAside['reason']);
		$this->assertEquals(MarketDeviceSetAside::WAITING, $eMarketDeviceSetAside['status']);
		$this->assertEquals($this->getAdmin()['id'], $eMarketDeviceSetAside['user']['id'], 'au nom du vendeur qui met de côté');
		$this->assertEquals(1, $eMarketDeviceSetAside['sequence']);

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $input);

		$this->assertEquals('setAside', $response['verdict'], 'renvoyée, la mise de côté rend la ligne gardée');
		$this->assertEquals(1, $this->getSetAsides($eSaleMarket)->count(), 'sans seconde ligne');
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'ni aucune vente');

		$this->returnService($eMarketDevice, 1);

		$cSignature = \securing\Signature::model()
			->select(['id'])
			->whereSource(\securing\Signature::MARKET_DEVICE_SET_ASIDE)
			->whereReference($eMarketDeviceSetAside['id'])
			->getCollection();

		$this->assertEquals(1, $cSignature->count(), 'signée une fois');
		$this->assertTrue($cSignature->first()['id'] > $signatureLast);
		$this->assertEquals([], $this->controlSetAsides($eSaleMarket));
		$this->assertEquals([], $this->controlChain(\securing\Signature::MARKET_DEVICE_SET_ASIDE, $signatureLast), 'la chaîne des mises de côté tient');

	}

	/** Le préfixe, étape du sceau : un sceau faux reste SEAL_INVALID, que rien ne reprend, sans avancer la séquence. */
	public function testSealInvalidStaysSealInvalid(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openRefusingMarket();

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1), str_repeat('ab', 32)));

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));

		$eMarketDeviceSetAside = $this->getSetAsides($eSaleMarket)->first();

		$this->assertEquals(MarketDeviceSetAside::SEAL_INVALID, $eMarketDeviceSetAside['reason'], 'jamais REFUSED');
		$this->assertEquals(0, $this->getSequence($eMarketDevice), 'la séquence n\'avance pas');

		$this->setPreparationStatus($eSaleMarket, Sale::SELLING);

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertEquals(['MarketDeviceSetAside::resume'], array_column($fw->get(), 1));
		$this->assertTrue($eSale->empty(), 'ne se reprend pas, même sur un marché qui vend');
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count());

	}

	/**
	 * Le préfixe, étape de la vente déjà reçue : la mise de côté d'une vente reçue rend cette vente, que l'appareil marque
	 * reçue, et n'écrit aucune ligne. Sans elle, une reprise ferait entrer la vente deux fois dans les totaux.
	 */
	public function testSaleAlreadyReceivedIsReturned(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$this->takeService($eSaleMarket, self::KEY);

		$input = $this->seal($eSaleMarket, $this->getInput(1));

		$response = $this->post('doSend', $eSaleMarket, $input);

		$this->assertEquals('received', $response['verdict'], json_encode($response));

		$saleId = $response['sale'];

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $input);

		$this->assertEquals('received', $response['verdict'], json_encode($response));
		$this->assertEquals($saleId, $response['sale'], 'sous l\'id de la vente reçue');
		$this->assertEquals(0, $this->getSetAsides($eSaleMarket)->count(), 'aucune ligne REFUSED');
		$this->assertEquals(1, Sale::model()->whereMarketParent($eSaleMarket)->count());

		// Le sceau se juge avant la vente reçue : un sceau faux n'obtient pas la vente d'un autre envoi
		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1), str_repeat('ab', 32)));

		$this->assertEquals(['setAside', NULL], [$response['verdict'], $response['sale']], 'un sceau faux sous le numéro reçu');
		$this->assertEquals([MarketDeviceSetAside::SEAL_INVALID], $this->getSetAsides($eSaleMarket)->getColumn('reason'));

		// La vente reçue se juge avant la mise de côté gardée sous le même numéro
		$response = $this->post('doSetAsideRefused', $eSaleMarket, $input);

		$this->assertEquals(['received', $saleId], [$response['verdict'], $response['sale']], 'la vente reçue passe avant la mise de côté du même numéro');

	}

	/**
	 * Le préfixe, étape de la mise de côté déjà gardée : une demande sous un numéro déjà mis de côté rend la ligne gardée,
	 * même quand le corps diffère, et n'en écrit pas de seconde.
	 */
	public function testSetAsideAlreadyKeptIsReturned(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY);
		$this->returnService($eMarketDevice, 0);

		$response = $this->post('doSend', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)));

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));

		$eMarketDeviceSetAside = $this->getSetAsides($eSaleMarket)->first();

		$this->assertEquals(MarketDeviceSetAside::SERVICE_RETURNED, $eMarketDeviceSetAside['reason']);

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1, ['soldAt' => \Clock::date().' 09:45:00'])));

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));

		$cMarketDeviceSetAside = $this->getSetAsides($eSaleMarket);

		$this->assertEquals(1, $cMarketDeviceSetAside->count(), 'sans seconde ligne');
		$this->assertEquals(
			$eMarketDeviceSetAside->extracts(['id', 'reason', 'content', 'sha256']),
			$cMarketDeviceSetAside->first()->extracts(['id', 'reason', 'content', 'sha256']),
			'la ligne gardée, son motif et son contenu, pas une ligne REFUSED'
		);

	}

	/**
	 * Chaque appareil numérote ses ventes depuis 1 : la vente 1 d'un second poste, mise de côté après celle du premier, a
	 * sa ligne à elle. Prise pour celle du premier, elle ne s'écrirait nulle part et l'appareil la dirait gardée.
	 */
	public function testEachDeviceKeepsItsOwnNumbers(): void {

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$eMarketDevice = $this->takeService($eSaleMarket, self::KEY);
		$eMarketDeviceOther = $this->takeService($eSaleMarket, self::KEY_OTHER);

		$this->setPreparationStatus($eSaleMarket, Sale::CONFIRMED);

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)));

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));

		$inputOther = $this->seal($eSaleMarket, $this->getInput(1, ['key' => self::KEY_OTHER, 'soldAt' => \Clock::date().' 09:45:00']));

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $inputOther);

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));

		$lines = $this->getSetAsides($eSaleMarket)->makeArray(fn(MarketDeviceSetAside $e) => [$e['marketDevice']['id'], $e['sequence'], $e['content']['soldAt']]);

		$this->assertEquals([
			[$eMarketDevice['id'], 1, \Clock::date().' 09:30:00'],
			[$eMarketDeviceOther['id'], 1, \Clock::date().' 09:45:00'],
		], array_values($lines), 'la vente 1 de chaque poste, sous son poste et avec son contenu');
		$this->assertEquals([1, 1], [$this->getSequence($eMarketDevice), $this->getSequence($eMarketDeviceOther)], 'chaque poste avance');

	}

	/**
	 * Le préfixe, étapes du service, de son secret et de son preneur : la vente d'un autre vendeur se garde sur l'appareil
	 * sans rien écrire, et l'erreur se lit dans le bandeau du geste ; une clé sans service, un service sans secret, ou un
	 * corps que build() refuse, se montrent dans l'écran de la vente, sans erreur jointe, et la vente reste sur l'appareil.
	 * Chaque cas porte aussi le défaut de l'étape suivante, et l'envoi, posté du même corps, pose le même refus.
	 */
	public function testRefusalsBeforeTheSealWriteNothing(): void {

		$eUserSeller = $this->createSeller();

		$eSaleMarket = $this->createMarket(['preparationStatus' => Sale::SELLING]);
		$this->takeService($eSaleMarket, self::KEY, NULL, $eUserSeller);
		$eMarketDeviceUnsealed = $this->takeService($eSaleMarket, self::KEY_UNSEALED, NULL, $eUserSeller);

		// Sans le Lib : un service pris avant le scellement, que plus aucun chemin n'écrit
		MarketDevice::model()->update($eMarketDeviceUnsealed, ['secret' => NULL]);

		$this->setPreparationStatus($eSaleMarket, Sale::CONFIRMED);

		$sealFalse = str_repeat('ab', 32);

		$cases = [
			'un autre vendeur' => [$this->seal($eSaleMarket, $this->getInput(1)), 'keep', ['MarketDevice::owner'], ['MarketDevice::owner']],
			'un autre vendeur, sous un sceau faux' => [$this->seal($eSaleMarket, $this->getInput(1), $sealFalse), 'keep', ['MarketDevice::owner'], ['MarketDevice::owner']],
			'un service sans secret, pris par un autre vendeur' => [$this->seal($eSaleMarket, $this->getInput(1, ['key' => self::KEY_UNSEALED]), $sealFalse), 'show', [], ['MarketDevice::unsealed']],
			'une clé sans service' => [$this->seal($eSaleMarket, $this->getInput(1, ['key' => self::KEY_UNKNOWN])), 'show', [], ['MarketDevice::service.required']],
			'un numéro invalide' => [$this->seal($eSaleMarket, $this->getInput(0)), 'show', [], ['Sale::marketSequence.check']],
		];

		foreach($cases as $case => [$input, $verdict, $shown, $fails]) {

			$response = $this->post('doSetAsideRefused', $eSaleMarket, $input);

			$this->assertEquals([$verdict, NULL, $shown], [$response['verdict'], $response['sale'], $response['shown']], $case.' : '.json_encode($response));

			$this->assertEquals($fails, $this->getFails(fn() => MarketLib::setAsideRefusedFromMarketDevice($eSaleMarket, $input, $this->getAdmin(), new MarketDevice())), $case.' : le refus nommé');
			$this->assertEquals($fails, $this->getFails(fn() => MarketLib::sendFromMarketDevice($eSaleMarket, $input, $this->getAdmin(), new MarketDevice())), $case.' : celui de l\'envoi');

			$this->assertEquals(0, $this->getSetAsides($eSaleMarket)->count(), $case.' : aucune ligne');

		}

		// Le témoin : la même vente, mise de côté par son vendeur
		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)), $eUserSeller);

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));
		$this->assertEquals(1, $this->getSetAsides($eSaleMarket)->count());
		$this->assertEquals($eUserSeller['id'], $this->getSetAsides($eSaleMarket)->first()['user']['id'], 'au nom de son vendeur');

	}

	/** Un poste déjà rendu, celui d'un poste précédent : la ligne REFUSED s'écrit, et sa séquence signée ne bouge pas. */
	public function testReturnedServiceKeepsItsSequence(): void {

		[$eSaleMarket, $eMarketDevice] = $this->openRefusingMarket();
		$this->returnService($eMarketDevice, 0);

		$response = $this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)));

		$this->assertEquals('setAside', $response['verdict'], json_encode($response));
		$this->assertEquals(MarketDeviceSetAside::REFUSED, $this->getSetAsides($eSaleMarket)->first()['reason']);
		$this->assertEquals(0, $this->getSequence($eMarketDevice));
		$this->assertEquals([], array_intersect_key(MarketDeviceLib::controlSignatures($this->eStructure), [$eMarketDevice['id'] => TRUE]), 'le contrôle du service reste juste');

	}

	/**
	 * M5 : un REFUSED se reprend une fois le marché en vente, jamais avant, ni dans une ferme école. La notification
	 * compte ce que le vendeur a mis de côté, à part de ce que le serveur a mis de côté seul.
	 */
	public function testResumeWaitsForTheMarketToSell(): void {

		[$eSaleMarket] = $this->openRefusingMarket();

		$this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)));
		$this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(2)));

		$cMarketDeviceSetAside = $this->getSetAsides($eSaleMarket);

		$eMarketDeviceSetAside = $cMarketDeviceSetAside->first();
		$eMarketDeviceSetAsideSchool = $cMarketDeviceSetAside->last();

		$this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(3), str_repeat('ab', 32)));

		$eNotification = NotificationLib::describe(NotificationLib::MARKET_DEVICE_SET_ASIDE, $this->eStructure, $eSaleMarket['id']);

		$this->assertEquals(3, $eNotification['content']['sales']);
		$this->assertEquals(2, $eNotification['content']['refused'], 'la notification compte les ventes mises de côté par le vendeur');

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertEquals(['MarketDeviceSetAside::resume'], array_column($fw->get(), 1), 'un marché qui ne vend pas');
		$this->assertTrue($eSale->empty());
		$this->assertEquals(MarketDeviceSetAside::WAITING, MarketDeviceSetAside::model()->whereId($eMarketDeviceSetAside)->getValue('status'), 'elle attend toujours');

		$this->setPreparationStatus($eSaleMarket, Sale::SELLING);

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertTrue($fw->ok(), json_encode($fw->get()));
		$this->assertTrue($eSale->exists(), 'la vente entre dans le marché qui vend');
		$this->assertEquals(MarketDeviceSetAside::RESUMED, MarketDeviceSetAside::model()->whereId($eMarketDeviceSetAside)->getValue('status'));

		$eStructure = new \structure\Structure([
			'id' => $this->eStructure['id'],
			'producerType' => \structure\Structure::SCHOOL,
		]);

		try {

			// Sans build() : l'étape `producerType.type` refuse SCHOOL, qu'aucun formulaire ne propose parce qu'une ferme
			// école naît de la copie de sa source. C'est cet état que le test éprouve
			\structure\StructureLib::update($eStructure, ['producerType']);

			$this->forgetProducerType();

			[$eSale, $fw] = $this->resume($eMarketDeviceSetAsideSchool);

			$this->assertEquals(['Sale::market.write'], array_column($fw->get(), 1), 'une ferme école');
			$this->assertTrue($eSale->empty());
			$this->assertEquals(MarketDeviceSetAside::WAITING, MarketDeviceSetAside::model()->whereId($eMarketDeviceSetAsideSchool)->getValue('status'));

		} finally {
			$this->forgetProducerType();
		}

		$this->assertEquals(1, Sale::model()->whereMarketParent($eSaleMarket)->count(), 'la seule vente reprise');

	}

	/** Le gérant écarte un REFUSED, même sur un marché qui ne vend pas : la vente n'entre plus au marché. */
	public function testRefusedSaleIsDismissed(): void {

		[$eSaleMarket] = $this->openRefusingMarket();

		$this->post('doSetAsideRefused', $eSaleMarket, $this->seal($eSaleMarket, $this->getInput(1)));

		$eMarketDeviceSetAside = $this->getSetAsides($eSaleMarket)->first();

		$this->assertEquals(MarketDeviceSetAside::REFUSED, $eMarketDeviceSetAside['reason']);
		$this->assertEquals([], $this->getFails(fn() => MarketDeviceSetAsideLib::dismiss($eMarketDeviceSetAside, $this->getAdmin())));

		$eMarketDeviceSetAside = $this->getSetAsides($eSaleMarket)->first();

		$this->assertEquals(MarketDeviceSetAside::DISMISSED, $eMarketDeviceSetAside['status']);
		$this->assertEquals($this->getAdmin()['id'], $eMarketDeviceSetAside['handledBy']['id'], 'au nom du gérant');
		$this->assertEquals([], $this->controlSetAsides($eSaleMarket));

		$this->setPreparationStatus($eSaleMarket, Sale::SELLING);

		[$eSale, $fw] = $this->resume($eMarketDeviceSetAside);

		$this->assertEquals(['MarketDeviceSetAside::handled'], array_column($fw->get(), 1), 'écartée, elle ne se reprend plus');
		$this->assertTrue($eSale->empty());
		$this->assertEquals(0, Sale::model()->whereMarketParent($eSaleMarket)->count());

	}

	protected function forgetProducerType(): void {
		new \ReflectionProperty(\structure\Structure::class, 'producerType')->setValue(NULL, []);
	}

}
?>
