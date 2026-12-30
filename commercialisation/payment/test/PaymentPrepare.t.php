<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * `PaymentTransactionLib::prepare()` ne fait que lire et construire les règlements : elle n'ouvre
 * plus de transaction. Celle qu'elle ouvrait restait ouverte sur chacun de ses refus
 * (`Payment::future`, règlement en ligne posté à la main), qui rendent la main par un `return`, et
 * l'appelant repartait avec un étage de trop. Témoin : `selling/SaleApi`,
 * `testUpdatePaymentsRejectsFuturePaidAt()`, par la route `sale/{id}/payments`.
 *
 * Un règlement payé qui revient à 0, ou avec un montant qui n'est pas un nombre, se refuse sous son
 * montant au lieu de sauter et d'être effacé ; une ligne neuve à 0 saute, et un règlement enregistré à 0 €
 * qui revient tel quel reste.
 *
 * Une liste de l'API qui redit les règlements tels qu'ils sont enregistrés se dit inchangée, et aucune autre.
 *
 * Une carte en ligne n'est posée que par l'encaissement Stripe : ni une ligne neuve ni un autre mode ne le
 * deviennent, et celle que Stripe n'atteste pas encore revient avec son statut, son montant et sa date.
 *
 * Le panneau renvoyé sans aucune ligne retire le règlement seul de la vente.
 *
 * Chaque cas sème son client, sa vente et son règlement dans F1, structure du décor, dans la transaction de la méthode.
 * `prepare()` n'écrit rien : il rend une collection que seul `replaceCollection()` enregistre.
 *
 * Lancement : dev/test package=payment file=PaymentPrepare
 */
class PaymentPrepareTest extends \dev\TransactionTest {

	use \structure\StructureConnectionFixture;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	private function getInput(\selling\Sale $eSale, string $paidAt): array {

		return [
			'id' => $eSale['id'],
			'payment' => ['', ''],
			'method' => [$this->getMethod(MethodLib::CASH)['id']],
			'status' => [Payment::PAID],
			'amountIncludingVat' => [5.0],
			'paidAt' => [$paidAt],
		];

	}

	public function testFutureRefusalLeavesTheCallerTransaction(): void {

		$eSale = $this->createSale();
		$states = \ModuleModel::getTransactionStates();

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getInput($eSale, date('Y-m-d', strtotime('+ 10 days'))));

		$this->assertTrue($fw->has('Payment::future'), 'un règlement daté dans le futur est refusé');
		$this->assertTrue($cPayment->empty(), 'et rien n\'est rendu à enregistrer');
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'la transaction de l\'appelant est rendue telle qu\'elle était');

		$cash = $this->getMethod(MethodLib::CASH)['id'];

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getForm(['', ''], [$cash, $cash], [Payment::PAID, Payment::PAID], ['3', '5'], [date('Y-m-d'), date('Y-m-d', strtotime('+ 10 days'))]));

		$this->assertTrue($fw->has('Payment::future'), 'après une ligne juste, il est refusé aussi');
		$this->assertTrue($cPayment->empty(), 'et la ligne juste n\'est pas rendue seule');

	}

	public function testAcceptedPaymentLeavesTheCallerTransaction(): void {

		$eSale = $this->createSale();
		$states = \ModuleModel::getTransactionStates();

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getInput($eSale, date('Y-m-d')));

		$this->assertTrue($fw->ok(), 'témoin : un règlement du jour passe');
		$this->assertEquals(1, $cPayment->count(), 'et se rend à enregistrer');
		$this->assertEquals($states, \ModuleModel::getTransactionStates(), 'la transaction de l\'appelant est rendue telle qu\'elle était');

	}

	/**
	 * Un règlement payé qui revient à 0, ou avec un montant qui n'est pas un nombre, se refuse sous
	 * son montant : la ligne sautait comme une ligne neuve sans montant, et le règlement enregistré
	 * était effacé sans un mot. Le formulaire comme l'API. Une case vidée se refusait déjà, par
	 * l'étape `empty` du montant. Après une ligne juste, le refus vaut pour tout l'envoi : rien n'est
	 * rendu à enregistrer, la ligne juste comprise.
	 */
	public function testAPaidPaymentThatLosesItsAmountIsRefused(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 12.0);
		$eSale = $this->getSaleOf($ePayment);

		$form = fn(mixed $amount) => [
			'id' => $eSale['id'],
			'payment' => [$ePayment['id'], ''],
			'method' => [$ePayment['method']['id']],
			'status' => [Payment::PAID],
			'amountIncludingVat' => [$amount],
			'paidAt' => [$ePayment['paidAt']]
		];

		$api = fn(mixed $amount) => ['payments' => [[
			'id' => $ePayment['id'],
			'method' => $ePayment['method']['id'],
			'status' => Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => $ePayment['paidAt']
		]]];

		// La ligne juste d'abord : elle est déjà retenue quand la seconde se refuse
		$after = [['', $ePayment['id']], [$ePayment['method']['id'], $ePayment['method']['id']], [Payment::PAID, Payment::PAID]];
		$dates = [date('Y-m-d'), $ePayment['paidAt']];

		foreach([
			'formulaire, montant à zéro' => [$form('0'), NULL, 'Payment::amountIncludingVat.empty', 0],
			'formulaire, montant qui n\'est pas un nombre' => [$form('abc'), NULL, 'Payment::amountIncludingVat.check', 0],
			'API, montant à zéro' => [$api(0), 'api', 'Payment::amountIncludingVat.empty', 0],
			'API, montant en tableau' => [$api([12]), 'api', 'Payment::amountIncludingVat.check', 0],
			'formulaire, montant à zéro après une ligne neuve juste' => [$this->getForm(...[...$after, ['3', '0'], $dates]), NULL, 'Payment::amountIncludingVat.empty', 1],
			'formulaire, montant qui n\'est pas un nombre après une ligne neuve juste' => [$this->getForm(...[...$after, ['3', 'abc'], $dates]), NULL, 'Payment::amountIncludingVat.check', 1],
			'API, montant à zéro après une ligne neuve juste' => [$this->getApi(...[...$after, [3, 0], $dates]), 'api', 'Payment::amountIncludingVat.empty', 1],
		] as $case => [$input, $origin, $failName, $position]) {

			$fw = new \FailWatch();

			$cPayment = PaymentTransactionLib::prepare($eSale, $input, $origin);

			$this->assertEquals([[$failName, 'amountIncludingVat['.$position.']']], array_map(fn(array $fail) => [$fail[1], $fail[3]], $fw->get()), $case.' : se refuse sous son montant');
			$this->assertTrue($cPayment->empty(), $case.' : aucun règlement n\'est rendu à enregistrer');

		}

		$fw = new \FailWatch();

		PaymentTransactionLib::prepare($eSale, $form((string)$ePayment['amountIncludingVat']));

		$this->assertTrue($fw->ok(), 'témoin : le règlement reposté tel quel est accepté');

	}

	/**
	 * Un règlement non payé sans montant, celui que la création d'une vente pose, reposté « Payé »
	 * à 0 se refuse sous son montant : il n'a pas été enregistré à 0 €, il n'a rien à reprendre, et
	 * sauter l'effacerait. Le cas sème sa vente et son règlement par un mode manuel : une carte en ligne
	 * que Stripe n'atteste pas se refuserait plus tôt, pour une autre raison (`Payment::method.online`).
	 */
	public function testANotPaidPaymentPostedPaidAtZeroIsRefused(): void {

		$ePayment = $this->createPaymentAlone(Payment::NOT_PAID, NULL);
		$eSale = $this->getSaleOf($ePayment);

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, [
			'id' => $eSale['id'],
			'payment' => [$ePayment['id'], ''],
			'method' => [$ePayment['method']['id']],
			'status' => [Payment::PAID],
			'amountIncludingVat' => ['0'],
			'paidAt' => [\Clock::date()]
		]);

		$this->assertEquals([['Payment::amountIncludingVat.empty', 'amountIncludingVat[0]']], array_map(fn(array $fail) => [$fail[1], $fail[3]], $fw->get()), 'le règlement non payé sans montant, reposté payé à 0, se refuse sous son montant');
		$this->assertTrue($cPayment->empty(), 'aucun règlement n\'est rendu à enregistrer');

	}

	/**
	 * Une ligne neuve à 0 n'est pas un règlement et saute sans refus, et un règlement enregistré à
	 * 0 € (vente à 0 €) reposté tel quel saute comme avant.
	 */
	public function testANewEmptyLineAndAZeroPaymentStillSkip(): void {

		$eSale = $this->createSale();

		$input = $this->getInput($eSale, date('Y-m-d'));
		$input['amountIncludingVat'] = ['0'];

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $input);

		$this->assertTrue($fw->ok(), 'une ligne neuve à 0 ne se refuse pas');
		$this->assertTrue($cPayment->empty(), 'une ligne neuve à 0 saute');

		$ePaymentZero = $this->createPaymentAlone(Payment::PAID, 0.0);
		$eSaleZero = $this->getSaleOf($ePaymentZero);

		$fw = new \FailWatch();

		PaymentTransactionLib::prepare($eSaleZero, [
			'id' => $eSaleZero['id'],
			'payment' => [$ePaymentZero['id'], ''],
			'method' => [$ePaymentZero['method']['id']],
			'status' => [Payment::PAID],
			'amountIncludingVat' => ['0'],
			'paidAt' => [$ePaymentZero['paidAt']]
		]);

		$this->assertTrue($fw->ok(), 'un règlement enregistré à 0 € et reposté tel quel ne se refuse pas');

	}

	/**
	 * La liste qui redit le règlement non payé avec son montant le rend tel quel et se dit inchangée (`$isUnchanged`). Une
	 * seule valeur qui change, une entrée de plus ou une origine autre que l'API la fait juger comme une liste qui change.
	 */
	public function testOnlyTheRecordedListIsUnchanged(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 12.5);
		$eSale = $this->getSaleOf($ePayment);

		// En direct : ni le formulaire ni l'API ne laissent un montant à un règlement non payé, qu'une boutique y pose
		Payment::model()->update($ePayment, ['status' => Payment::NOT_PAID, 'paidAt' => NULL]);

		$id = $ePayment['id'];
		$method = $ePayment['method']['id'];
		$transfer = $this->getMethod(MethodLib::TRANSFER)['id'];

		$prepare = function(array $payments, ?string $origin = 'api') use($eSale): array {

			$fw = new \FailWatch();
			$cPayment = PaymentTransactionLib::prepare($eSale, ($origin === 'form') ? $this->getForm(...array_map(fn(string $key) => array_column($payments, $key), ['id', 'method', 'status', 'amountIncludingVat', 'paidAt'])) : ['payments' => $payments], $origin, isUnchanged: $isUnchanged);

			return [$isUnchanged, $fw->ok(), $fw->ok() ? array_values($cPayment->makeArray(fn(Payment $e) => [$e['method']['id'], $e['status'], $e['amountIncludingVat'], $e['paidAt']])) : []];

		};

		$recorded = ['id' => $id, 'method' => $method, 'status' => Payment::NOT_PAID, 'amountIncludingVat' => 12.5, 'paidAt' => NULL];
		$kept = [[$method, Payment::NOT_PAID, 12.5, NULL]];

		foreach([
			'telle quelle' => [],
			'en texte' => ['id' => '0'.$id, 'method' => (string)$method, 'amountIncludingVat' => '12.50', 'paidAt' => ''],
		] as $case => $values) {
			$this->assertEquals([TRUE, TRUE, $kept], $prepare([$values + $recorded]), $case);
		}

		$erased = [[$method, Payment::NOT_PAID, NULL, NULL]];
		$today = \Clock::date();

		foreach([
			'mode' => [['method' => $transfer], [[$transfer, Payment::NOT_PAID, NULL, NULL]]],
			'statut' => [['status' => Payment::PAID, 'paidAt' => $today], [[$method, Payment::PAID, 12.5, $today]]],
			'montant' => [['amountIncludingVat' => 12.51], $erased],
			'montant à null' => [['amountIncludingVat' => NULL], $erased],
			'date' => [['paidAt' => $today], $erased],
		] as $case => [$values, $prepared]) {
			foreach(['api', 'form', 'reader'] as $origin) {
				$this->assertEquals([FALSE, TRUE, $prepared], $prepare([$values + $recorded], $origin), $case.', '.$origin.' : la liste change');
			}
		}

		$this->assertEquals([FALSE, TRUE, []], $prepare([]), 'vide : la liste change');

		// Vide sur une vente sans règlement, elle en efface encore le statut, « Ne sera pas payé » par exemple
		PaymentTransactionLib::prepare($this->createSale(), ['payments' => []], 'api', isUnchanged: $isUnchanged);
		$this->assertFalse($isUnchanged, 'vide, sur une vente sans règlement');

		$this->assertEquals([FALSE, FALSE, []], $prepare([$recorded, ['id' => NULL] + $recorded]), 'une entrée de plus : la liste change');

		foreach(['form', 'reader'] as $origin) {
			$this->assertEquals([FALSE, TRUE, $kept], $prepare([$recorded], $origin), $origin.' : le règlement non payé garde son montant, et la pièce se recalcule');
		}

		// Un second règlement, que la liste d'un seul supprime, et qui ne se remplace pas par le premier répété
		$this->inStructure($eSale['structure'], fn() => PaymentTransactionLib::createForTransaction($eSale, new Payment([
			'method' => $this->getMethod(MethodLib::CASH),
			'status' => Payment::PAID,
			'amountIncludingVat' => 1.0,
			'paidAt' => $today,
		])));

		$this->assertEquals([FALSE, TRUE], array_slice($prepare([$recorded]), 0, 2), 'une entrée de moins : la liste change');
		$this->assertFalse($prepare([$recorded, $recorded])[0], 'le même règlement deux fois n\'est pas la liste enregistrée');

	}

	/** Une liste inchangée se refuse quand un règlement est noté pendant son traitement : ce n'est plus la liste complète. */
	public function testTheUnchangedListIsRefusedOncePaymentsMoved(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 12.5);
		$eSale = $this->getSaleOf($ePayment);

		$this->inStructure($eSale['structure'], function() use($ePayment, $eSale): void {

			$state = PaymentTransactionLib::getState($eSale);
			$cPayment = PaymentTransactionLib::prepare($eSale, $this->getApi([$ePayment['id']], [$ePayment['method']['id']], [Payment::PAID], [12.5], [$ePayment['paidAt']]), 'api', isUnchanged: $isUnchanged);

			PaymentTransactionLib::createForTransaction($eSale, new Payment([
				'method' => $this->getMethod(MethodLib::CASH),
				'status' => Payment::PAID,
				'amountIncludingVat' => 1.0,
				'paidAt' => \Clock::date(),
			]));

			$fw = new \FailWatch();

			PaymentTransactionLib::replaceCollection($eSale, $cPayment, ['externalId'], $state, $isUnchanged);

			$this->assertEquals([TRUE, TRUE], [$isUnchanged, $fw->has('Payment::concurrent')]);
			$this->assertEquals([12.5, 1.0], array_values(PaymentTransactionLib::getAll($eSale)->getColumn('amountIncludingVat')), 'les deux règlements restent');

		});

	}

	/** Un règlement payé à 0 renvoyé tel quel reste à côté d'un règlement neuf, et une ligne neuve à 0 saute. */
	public function testAZeroPaymentStaysBesideANewOne(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 0.0);
		$eSale = $this->getSaleOf($ePayment);

		$cash = $ePayment['method']['id'];
		$today = \Clock::date();
		$lines = [[$ePayment['id'], '', ''], [$cash, $cash, $cash], [Payment::PAID, Payment::PAID, Payment::PAID], ['0', '3', '0'], [$ePayment['paidAt'], $today, $today]];

		foreach([
			'api' => $this->getApi(...$lines),
			'form' => $this->getForm(...$lines),
			'reader' => $this->getApi(...$lines),
		] as $origin => $input) {

			$fw = new \FailWatch();
			$cPayment = PaymentTransactionLib::prepare($eSale, $input, $origin);

			$this->assertEquals([TRUE, [0.0, 3.0]], [$fw->ok(), array_values($cPayment->getColumn('amountIncludingVat'))], $origin);

		}

	}

	/**
	 * Un statut oublié et le montant oublié d'un règlement neuf ne se refusent qu'à l'API. Ailleurs, le règlement sans statut
	 * se range comme avant, et la ligne neuve sans montant saute.
	 */
	public function testAnIncompleteLineIsRefusedOnlyFromTheApi(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 12.0);
		$eSale = $this->getSaleOf($ePayment);

		$method = $ePayment['method']['id'];
		$today = \Clock::date();

		foreach([
			'statut vide' => [[$ePayment['id']], [$method], [''], ['12'], [$today], 'Payment::status.missing', 'status[0]', [Payment::NOT_PAID]],
			'statut absent' => [[$ePayment['id']], [$method], [NULL], ['12'], [$today], 'Payment::status.missing', 'status[0]', [Payment::NOT_PAID]],
			'ligne neuve sans montant' => [[''], [$method], [Payment::PAID], [NULL], [$today], 'Payment::amountIncludingVat.empty', 'amountIncludingVat[0]', []],
			'ligne neuve vide, sous un règlement' => [[$ePayment['id'], ''], [$method, $method], [Payment::PAID, ''], ['12', NULL], [$today, $today], 'Payment::status.missing', 'status[1]', [Payment::PAID]],
		] as $case => [$ids, $methods, $statuses, $amounts, $dates, $failName, $wrapper, $statusesPrepared]) {

			foreach(['form', NULL] as $origin) {

				$fw = new \FailWatch();

				$cPayment = PaymentTransactionLib::prepare($eSale, $this->getForm($ids, $methods, $statuses, $amounts, $dates), $origin);

				$this->assertEquals([[], $statusesPrepared], [$fw->get(), $cPayment->getColumn('status')], $case.' : passe hors de l\'API, origine '.json_encode($origin));

			}

			$this->assertPrepareRefused($eSale, $this->getApi($ids, $methods, $statuses, $amounts, $dates), 'api', $failName, $wrapper, $case.', par l\'API');

		}

	}

	/**
	 * Un règlement saisi à la main ne devient pas une carte en ligne, ni par le formulaire ni par l'API, et une ligne neuve
	 * non plus, à 0 € comprise, qui sautait avant d'être refusée.
	 */
	public function testAManualPaymentDoesNotBecomeOnline(): void {

		$ePayment = $this->createPaymentAlone(Payment::PAID, 12.0);
		$eSale = $this->getSaleOf($ePayment);
		$eMethodOnline = $this->getMethod(MethodLib::ONLINE_CARD);

		$amount = (string)$ePayment['amountIncludingVat'];

		foreach([
			'formulaire, règlement existant' => [$this->getForm([$ePayment['id']], [$eMethodOnline['id']], [Payment::PAID], [$amount], [$ePayment['paidAt']]), NULL],
			'API, règlement existant' => [$this->getApi([$ePayment['id']], [$eMethodOnline['id']], [Payment::PAID], [$amount], [$ePayment['paidAt']]), 'api'],
			'formulaire, ligne neuve' => [$this->getForm([$ePayment['id'], ''], [$ePayment['method']['id'], $eMethodOnline['id']], [Payment::PAID, ''], [$amount, '3'], [$ePayment['paidAt'], date('Y-m-d')]), NULL],
			'formulaire, ligne neuve à 0 €' => [$this->getForm([$ePayment['id'], ''], [$ePayment['method']['id'], $eMethodOnline['id']], [Payment::PAID, ''], [$amount, '0'], [$ePayment['paidAt'], date('Y-m-d')]), NULL],
		] as $case => [$input, $origin]) {

			$position = count($input['payments'] ?? $input['method']) - 1;

			$this->assertPrepareRefused($eSale, $input, $origin, 'Payment::method.online', 'payment['.$position.']', $case);

		}

	}

	/**
	 * Une carte en ligne que Stripe n'atteste pas revient telle quelle : non payée, elle ne se passe pas payée, ni seule ni
	 * à côté d'une ligne neuve qui forcerait son statut ; payée, elle garde son montant et sa date. Elle change de mode.
	 */
	public function testAnUnattestedOnlinePaymentComesBackUnchanged(): void {

		$ePaymentWaiting = $this->createPaymentAlone(Payment::NOT_PAID, NULL, MethodLib::ONLINE_CARD);
		$ePaymentPaid = $this->createPaymentAlone(Payment::PAID, 12.0, MethodLib::ONLINE_CARD);

		$eSale = $this->getSaleOf($ePaymentWaiting);
		$eMethodOther = $this->getMethod(MethodLib::CASH);
		$online = $ePaymentWaiting['method']['id'];

		$fw = new \FailWatch();
		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getForm([$ePaymentWaiting['id']], [$online], [Payment::NOT_PAID], [''], ['']));
		$this->assertTrue($fw->ok() and $cPayment->count() === 1, 'témoin : la carte en ligne non payée repostée telle quelle est acceptée');

		$this->assertPrepareRefused($eSale, $this->getForm([$ePaymentWaiting['id']], [$online], [Payment::PAID], ['5'], [date('Y-m-d')]), NULL, 'Payment::method.online', 'payment[0]', 'non payée passée payée');
		$this->assertPrepareRefused($eSale, $this->getForm(['', $ePaymentWaiting['id']], [$eMethodOther['id'], $online], ['', ''], ['3', '5'], [date('Y-m-d'), date('Y-m-d')]), NULL, 'Payment::method.onlineWaiting', 'payment[1]', 'non payée après une ligne neuve juste');

		$fw = new \FailWatch();
		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getForm([$ePaymentWaiting['id']], [$eMethodOther['id']], [Payment::NOT_PAID], [''], ['']));
		$this->assertTrue($fw->ok() and $cPayment->count() === 1, 'la carte en ligne non payée change de mode');

		// En direct : seul le prestataire met une carte en échec (`PaymentLib::unpay()`)
		Payment::model()->update($ePaymentWaiting, ['status' => Payment::FAILED]);

		$fw = new \FailWatch();
		PaymentTransactionLib::prepare($eSale, $this->getForm([$ePaymentWaiting['id']], [$online], [Payment::FAILED], [''], ['']));
		$this->assertTrue($fw->ok(), 'témoin : la carte en ligne en échec repostée telle quelle est acceptée');

		$this->assertPrepareRefused($eSale, $this->getForm(['', $ePaymentWaiting['id']], [$eMethodOther['id'], $online], ['', ''], ['3', '5'], [date('Y-m-d'), date('Y-m-d')]), NULL, 'Payment::method.onlineWaiting', 'payment[1]', 'en échec après une ligne neuve juste');

		$eSalePaid = $this->getSaleOf($ePaymentPaid);
		$onlinePaid = $ePaymentPaid['method']['id'];
		$amount = (string)$ePaymentPaid['amountIncludingVat'];
		$amountOther = (string)($ePaymentPaid['amountIncludingVat'] + 1);

		$fw = new \FailWatch();
		PaymentTransactionLib::prepare($eSalePaid, $this->getForm([$ePaymentPaid['id']], [$onlinePaid], [Payment::PAID], [$amount], [$ePaymentPaid['paidAt']]));
		$this->assertTrue($fw->ok(), 'témoin : la carte en ligne payée repostée telle quelle est acceptée');

		$fw = new \FailWatch();
		PaymentTransactionLib::prepare($eSalePaid, $this->getForm([$ePaymentPaid['id'], ''], [$onlinePaid, $eMethodOther['id']], ['', ''], [$amount, '3'], [$ePaymentPaid['paidAt'], date('Y-m-d')]));
		$this->assertTrue($fw->ok(), 'la carte en ligne payée, inchangée, accepte une ligne ajoutée à côté');

		foreach([
			'payée, montant changé' => [$this->getForm([$ePaymentPaid['id']], [$onlinePaid], [Payment::PAID], [$amountOther], [$ePaymentPaid['paidAt']]), NULL],
			'payée, montant changé après une ligne neuve juste' => [$this->getForm(['', $ePaymentPaid['id']], [$eMethodOther['id'], $onlinePaid], ['', ''], ['3', $amountOther], [date('Y-m-d'), $ePaymentPaid['paidAt']]), NULL],
			'payée, date changée' => [$this->getForm([$ePaymentPaid['id']], [$onlinePaid], [Payment::PAID], [$amount], [date('Y-m-d', strtotime($ePaymentPaid['paidAt'].' - 1 day'))]), NULL],
			'payée, repostée par l\'API sans date' => [$this->getApi([$ePaymentPaid['id']], [$onlinePaid], [Payment::PAID], [$amount], [NULL]), 'api'],
			'payée, repassée non payée' => [$this->getForm([$ePaymentPaid['id']], [$onlinePaid], [Payment::NOT_PAID], [''], ['']), NULL],
		] as $case => [$input, $origin]) {

			$position = count($input['payments'] ?? $input['method']) - 1;

			$this->assertPrepareRefused($eSalePaid, $input, $origin, 'Payment::method.online', 'payment['.$position.']', $case);

		}

		$fw = new \FailWatch();
		$cPayment = PaymentTransactionLib::prepare($eSalePaid, $this->getForm([$ePaymentPaid['id']], [$eMethodOther['id']], [Payment::PAID], [$amount], [$ePaymentPaid['paidAt']]));
		$this->assertTrue($fw->ok() and $cPayment->count() === 1, 'la carte en ligne payée passe en espèces');

	}

	/**
	 * Le geste groupé « Payé » ne passe pas payée une carte en ligne qui attend Stripe (`updatePaid()`).
	 */
	public function testTheGroupedPaidGestureLeavesAnOnlinePaymentWaiting(): void {

		$ePayment = $this->createPaymentAlone(Payment::NOT_PAID, NULL, MethodLib::ONLINE_CARD);
		$eSale = $this->getSaleOf($ePayment);

		$fw = new \FailWatch();
		PaymentTransactionLib::updatePaid($eSale, [], date('Y-m-d'));
		$this->assertTrue($fw->has('Payment::method.online'), 'la carte en ligne non payée est refusée');
		$this->assertEquals(Payment::NOT_PAID, Payment::model()->select('status')->whereId($ePayment)->get()['status'], 'et reste non payée');

	}

	/** La croix du panneau retire la ligne : il ne poste plus que son gabarit, et le règlement seul de la vente s'efface. */
	public function testAFormWithoutLineRemovesTheSinglePayment(): void {

		$ePayment = $this->createPaymentAlone(Payment::NOT_PAID, NULL);
		$eSale = $this->getSaleOf($ePayment);

		$this->assertEquals(1, Payment::model()->whereSale($eSale)->count(), 'témoin : la vente porte son règlement');

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $this->getForm([], [''], [''], [''], ['']));

		$this->assertTrue($fw->ok(), 'le panneau sans ligne n\'est pas refusé');

		$this->inStructure($this->getStructure(), fn() => PaymentTransactionLib::replaceCollection($eSale, $cPayment));

		$this->assertTrue($fw->ok(), 'le retrait n\'est pas refusé');
		$this->assertEquals(0, Payment::model()->whereSale($eSale)->count(), 'la vente ne porte plus de règlement');

	}

	/** Une ligne neuve au montant vide se refuse sous sa ligne, et aucun total ne se calcule sur elle. */
	public function testAnEmptyAmountIsRefusedUnderItsLine(): void {

		$eSale = $this->createSale();

		$cash = $this->getMethod(MethodLib::CASH)['id'];
		$today = \Clock::date();

		$warnings = [];

		set_error_handler(function(int $errno, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {

			$this->assertPrepareRefused(
				$eSale,
				$this->getForm(['', ''], [$cash, $cash], [Payment::PAID, ''], ['3', ''], [$today, $today]),
				'form',
				'Payment::amountIncludingVat.empty',
				'amountIncludingVat[1]',
				'un second règlement sans montant'
			);

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'le montant absent n\'est pas lu');

	}

	private function assertPrepareRefused(\selling\Sale $eSale, array $input, ?string $origin, string $failName, string $wrapper, string $case): void {

		$fw = new \FailWatch();

		$cPayment = PaymentTransactionLib::prepare($eSale, $input, $origin);

		$this->assertEquals([[$failName, $wrapper]], array_map(fn(array $fail) => [$fail[1], $fail[3]], $fw->get()), $case.' : se refuse, sous sa ligne');
		$this->assertTrue($cPayment->empty(), $case.' : aucun règlement n\'est rendu à enregistrer');

	}

	private function getForm(array $ids, array $methods, array $statuses, array $amounts, array $dates): array {

		return [
			'id' => '',
			'payment' => [...$ids, ''],
			'method' => $methods,
			'status' => $statuses,
			'amountIncludingVat' => $amounts,
			'paidAt' => $dates
		];

	}

	private function getApi(array $ids, array $methods, array $statuses, array $amounts, array $dates): array {

		$payments = [];

		foreach($ids as $position => $id) {
			$payments[] = [
				'id' => $id,
				'method' => $methods[$position],
				'status' => $statuses[$position],
				'amountIncludingVat' => $amounts[$position] === NULL ? NULL : (float)$amounts[$position],
				'paidAt' => $dates[$position]
			];
		}

		return ['payments' => $payments];

	}

	private function getSaleOf(Payment $ePayment): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($ePayment['sale']['id'])
			->get();

	}

	/** Un mode de règlement de F1, posé par le décor. */
	private function getMethod(string $fqn): Method {

		$eMethod = MethodLib::getByFqn($this->getStructure(), $fqn);

		$this->assertDecorPresent($eMethod->notEmpty(), 'le mode « '.$fqn.' » de F1');

		return $eMethod;

	}

	private function getStructure(): \structure\Structure {
		return \structure\StructureLib::getById(\structure\FixtureLib::F1);
	}

	/** Une vente livrée du jour dans F1, sans article, donc à 0 €, et sans règlement. */
	private function createSale(): \selling\Sale {

		$eStructure = $this->getStructure();

		return $this->inStructure($eStructure, function() use($eStructure) {

			$eCustomer = new \selling\Customer([
				'structure' => $eStructure,
				'type' => \selling\Customer::PRIVATE,
				'destination' => \selling\Customer::INDIVIDUAL,
				'user' => new \user\User(),
				'firstName' => 'Règlement',
				'lastName' => 'seul',
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			// Sans build() : il aurait vérifié les noms et les pays postés par le formulaire, que le décor fixe lui-même
			\selling\CustomerLib::create($eCustomer);

			$eSale = new \selling\Sale([
				'structure' => $eStructure,
				'profile' => \selling\Sale::SALE,
				'customer' => $eCustomer,
				'type' => $eCustomer['type'],
				'taxes' => \selling\Sale::INCLUDING,
				'preparationStatus' => \selling\Sale::DELIVERED,
				'deliveredAt' => \Clock::date(),
				'shop' => new \shop\Shop(),
				'shopDate' => new \shop\Date(),
				'shopPoint' => new \shop\Point(),
				'discountPercent' => 0,
				'discountValue' => 0,
			]);

			// Sans build(), comme le décor du catalogue (`\catalog\CatalogFixtureTest::createSale()`) : une vente livrée
			// du jour, sans article, donc à 0 €
			\selling\SaleLib::fillVat($eSale);
			\selling\SaleLib::create($eSale);

			return \selling\SaleLib::getById($eSale['id']);

		});

	}

	/**
	 * Une vente de F1 réglée d'un seul règlement, payé à `$amount` ou non payé sans montant ni date. Une carte en ligne
	 * semée ainsi n'a ni session d'encaissement ni identifiant de Stripe, donc rien qui l'atteste. Rend le règlement relu.
	 */
	private function createPaymentAlone(string $status, ?float $amount, string $fqn = MethodLib::CASH): Payment {

		$eSale = $this->createSale();
		$eMethod = $this->getMethod($fqn);

		return $this->inStructure($eSale['structure'], function() use($eSale, $eMethod, $status, $amount) {

			// Sans `build()`, qui refuse à la saisie un montant nul (`Payment::amountIncludingVat.empty`) et une carte en ligne
			// (`Payment::method.online`) : le décor pose le règlement que la création d'une vente ou Stripe laisse en base
			$ePayment = new Payment([
				'method' => $eMethod,
				'status' => $status,
				'amountIncludingVat' => $amount,
				'paidAt' => match($status) {
					Payment::PAID => \Clock::date(),
					Payment::NOT_PAID => NULL
				},
			]);

			PaymentTransactionLib::createForTransaction($eSale, $ePayment);

			return Payment::model()
				->select(['id', 'sale', 'method', 'amountIncludingVat', 'paidAt'])
				->whereId($ePayment['id'])
				->get();

		});

	}

}
?>
