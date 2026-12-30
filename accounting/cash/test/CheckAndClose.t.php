<?php
namespace cash;

/**
 * Les refus de « Valider jusqu'au … » (`register:doClose`, `RegisterLib::checkAndClose()`), lus sous le verrou du cahier
 * dans la transaction qui valide, sur le cahier que la page avait lu avant qu'un autre geste change la base. La
 * transaction du test englobe celle du geste, qui lui rend son étage avec le refus sans la défaire (`RegisterLib::close()`) :
 * chaque cas relit ensuite le brouillon et la date validée.
 *
 * Lancement : dev/test package=cash file=CheckAndClose
 */
class CheckAndCloseTest extends RegisterFixtureTest {

	const AMOUNT = 18.40;

	protected function getMethod(): \payment\Method {

		return $this->once('method', fn() => $this->createMethod());

	}

	/**
	 * Une transaction en attente écrite après la lecture de la page, datée dans la période : « Valider jusqu'au … »
	 * relit les refus sous le verrou et refuse, sans valider le brouillon de la période.
	 */
	public function testTheRouteRefusesAWaitingTransactionWrittenAfterTheRead(): void {

		$this->setAdminOnline();

		$date = CashUi::getFirstDate();
		$closeDate = date('Y-m-t', strtotime($date));

		$eRegister = $this->createRegisterOpen();
		$closedAt = RegisterLib::getById($eRegister['id'])['closedAt'];
		$eCash = $this->createCredit($eRegister, $date);

		$eRegisterRead = RegisterLib::getById($eRegister['id']);

		$this->assertEquals(0, TransactionLib::countWaitingUntil($eRegisterRead, $closeDate), 'aucune transaction n\'attend à la lecture de la page');

		$eImport = new Import([
			'register' => $eRegister,
			'partner' => Import::SUMUP,
			'startDate' => $date.' 00:00:00',
			'endDate' => $date.' 23:59:59',
			'result' => [],
			'status' => Import::PROCESSING,
		]);

		ImportLib::create($eImport);

		$eTransaction = new Transaction([
			'register' => $eRegister,
			'partner' => Transaction::SUMUP,
			'import' => $eImport,
			'externalId' => 'verrou_validation_'.$date,
			'date' => $date.' 10:00:00',
			'amount' => 5.0,
			'type' => Transaction::CREDIT,
			'source' => NULL,
			'status' => Transaction::WAITING,
		]);

		// Une transaction n'a pas de Lib d'écriture hors import : les tests voisins l'insèrent de même
		Transaction::model()->insert($eTransaction);

		$refusal = NULL;

		try {
			RegisterLib::checkAndClose($eRegisterRead, $closeDate);
		} catch(\FailAction $action) {
			$refusal = $action;
		}

		$this->assertTrue($refusal?->getFailWatch()->has('Register::closeTransactionWaiting') ?? FALSE, 'la validation est refusée pour la transaction en attente');
		$this->assertTrue(Cash::model()->whereId($eCash['id'])->whereStatus(Cash::VALID)->exists() === FALSE, 'le brouillon n\'est pas validé');
		$this->assertEquals($closedAt, RegisterLib::getById($eRegister['id'])['closedAt'], 'la date validée ne bouge pas');

	}

	/**
	 * Une opération encore à importer dans la période : l'écran ne propose que « Importer et valider », et un envoi
	 * forgé à « Valider jusqu'au … », ou une vente réglée entre l'affichage et le clic, se refuse avec son message sans
	 * rien valider.
	 */
	public function testTheRouteRefusesAnOperationToImport(): void {

		$this->setAdminOnline();

		$date = CashUi::getFirstDate();
		$closeDate = date('Y-m-t', strtotime($date));

		$eRegister = $this->createRegisterOpen();
		$closedAt = RegisterLib::getById($eRegister['id'])['closedAt'];
		$eCash = $this->createCredit($eRegister, $date);
		$eSale = $this->createSale(self::AMOUNT, $date);

		$this->assertEquals(1, SuggestionLib::getUntilClose(SuggestionLib::getAllForRegister($eRegister, $date), $closeDate)->count(), 'la vente du décor est à importer jusqu\'à la date');

		$refusal = NULL;

		try {
			RegisterLib::checkAndClose(RegisterLib::getById($eRegister['id']), $closeDate);
		} catch(\FailAction $action) {
			$refusal = $action;
		}

		$this->assertTrue($refusal?->getFailWatch()->has('Register::closeImportPending') ?? FALSE, 'la validation est refusée pour l\'opération à importer');

		$message = AlertUi::getError('Register::closeImportPending');
		$this->assertTrue($message instanceof \Closure and is_string($message(1, $eRegister, substr($closeDate, 0, 7))), 'le refus a un message');

		$this->assertTrue(Cash::model()->whereSale($eSale)->exists() === FALSE, 'la vente n\'est pas importée');
		$this->assertTrue(Cash::model()->whereId($eCash['id'])->whereStatus(Cash::VALID)->exists() === FALSE, 'le brouillon n\'est pas validé');
		$this->assertEquals($closedAt, RegisterLib::getById($eRegister['id'])['closedAt'], 'la date validée ne bouge pas');

	}

	/**
	 * Un cahier désactivé entre l'affichage de la carte et le clic : « Valider jusqu'au … » relit son état sous le verrou
	 * et le refuse.
	 */
	public function testTheRouteRereadsTheGuard(): void {

		$this->setAdminOnline();

		$date = CashUi::getFirstDate();

		$eRegister = $this->createRegisterOpen();
		$closedAt = RegisterLib::getById($eRegister['id'])['closedAt'];
		$eCash = $this->createCredit($eRegister, $date);

		$eRegisterRead = RegisterLib::getById($eRegister['id']);

		$this->assertTrue($eRegisterRead->acceptClose(), 'le cahier lu par la page accepte la validation');

		// Sans le Lib : l'autre geste qui désactive le cahier n'est pas ce qui s'éprouve ici, seulement l'état qu'il laisse
		Register::model()->update($eRegister, ['status' => Register::INACTIVE]);

		$refused = FALSE;

		try {
			RegisterLib::checkAndClose($eRegisterRead, date('Y-m-t', strtotime($date)));
		} catch(\NotExpectedAction) {
			$refused = TRUE;
		}

		$this->assertTrue($refused, 'la validation relit le cahier et le refuse');
		$this->assertTrue(Cash::model()->whereId($eCash['id'])->whereStatus(Cash::VALID)->exists() === FALSE, 'le brouillon n\'est pas validé');
		$this->assertEquals($closedAt, RegisterLib::getById($eRegister['id'])['closedAt'], 'la date validée ne bouge pas');

	}

	/** Un brouillon de la période, que la validation passerait. Sans build() : le décor pose la recette entière, sans formulaire. */
	private function createCredit(Register $eRegister, string $date): Cash {

		$eCash = new Cash([
			'register' => $eRegister,
			'date' => $date,
			'type' => Cash::CREDIT,
			'source' => Cash::OTHER,
			'amountIncludingVat' => 12.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]);

		CashLib::create($eCash);

		return $eCash;

	}

}
?>
