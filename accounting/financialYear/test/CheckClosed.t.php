<?php
namespace financialYear;

/**
 * `FinancialYear::acceptCheck()` lisait le droit, le livre des recettes et la simulation, jamais le statut. Sur un
 * exercice clos, les gestes de l'écran de clôture qu'il garde passaient donc : cocher et décocher un point, saisir
 * les montants confrontés, déposer et supprimer une pièce, passer une écriture. Le dossier de clôture bougeait après coup, les écritures
 * restant verrouillées. Le cas joue ces gestes par leur route sur 2025 de F1, clos, et attend le refus de
 * la clôture, par un message puisque l'écran a pu rester ouvert pendant elle, sans rien d'écrit ; la pièce déposée
 * avant la clôture reste téléchargeable. Sur 2026, ouvert et terminé, la coche passe toujours. Un exercice clos après
 * la lecture de la page est refusé par la relecture du statut sous le verrou de l'exercice (`ReconciliationLib::lockForCheck()`).
 *
 * L'horloge est posée au 15 janvier 2027 : 2026 n'est plus une simulation (`isClosingSimulation()`).
 *
 * Lancement : dev/test package=financialYear file=CheckClosed
 */
class CheckClosedTest extends \account\AccountingTest {

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-01-15 10:00:00');

		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());
		\structure\Structure::setConnected(\structure\StructureLib::getById(static::STRUCTURE));

	}

	public function testClosedRefusesEveryGesture(): void {

		$eFinancialYear = $this->financialYearByYear('2025');

		$this->assertTrue($eFinancialYear->isClosed(), '2025 de F1 est clos');
		$this->assertFalse($eFinancialYear->acceptCheck(), 'l\'écran ne propose aucun geste sur un exercice clos');

		$this->addBankMovement($eFinancialYear);

		$check = $this->getFileCheck($eFinancialYear);
		$reference = $this->getFileReference($check);

		// La coche et la pièce d'avant la clôture, posées par leur Lib : ce sont elles que les gestes refusés
		// décocheraient et supprimeraient.
		CheckLib::verify($eFinancialYear, $check['key'], ClosingLib::getCheckSignature($check));
		FileLib::save($eFinancialYear, ReconciliationLib::getFileType($check['key']), 'releve.pdf', 'pièce de la clôture', $reference);

		$before = $this->getDossier($eFinancialYear);

		$stack = new \ReflectionProperty(\ModuleModel::class, 'dbTransactionStack');
		$stackBefore = $stack->getValue();

		$gestures = [
			'cocher' => ['doToggleCheck', ['checkKey' => $check['key'], 'verified' => '1']],
			'décocher' => ['doToggleCheck', ['checkKey' => $check['key'], 'verified' => '0']],
			'saisir un montant' => ['doReconcile', ['checkKey' => $check['key'], 'amount' => [$reference => '123.45']]],
			'déposer une pièce' => ['doReconcileFile', ['checkKey' => $check['key'], 'reference' => $reference]],
			'supprimer une pièce' => ['doDeleteReconcileFile', ['checkKey' => $check['key'], 'reference' => $reference]],
			'passer une écriture' => ['doWriteReconciliationEntry', ['checkKey' => $check['key'], 'reference' => $reference]],
		];

		foreach($gestures as $label => [$action, $input]) {

			$result = $this->runPage($action, 'POST', ['id' => (string)$eFinancialYear['id']] + $input);

			$this->assertTrue($result instanceof \FailAction, $label.' : la route refuse l\'exercice clos par un message ('.get_class($result).')');
			$this->assertEquals('financialYear\\FinancialYear::checkClosed', new \ReflectionProperty(\FailAction::class, 'fail')->getValue($result), $label.' : celui de la clôture');
			$this->assertEquals($stackBefore, $stack->getValue(), $label.' : aucune transaction ne reste ouverte');
			$this->assertEquals($before, $this->getDossier($eFinancialYear), $label.' : le dossier de clôture reste tel qu\'il était');

		}

		$result = $this->runPage('downloadReconcileFile', 'GET', ['id' => (string)$eFinancialYear['id'], 'checkKey' => $check['key'], 'reference' => $reference]);

		$this->assertTrue($result instanceof \DataAction, 'la pièce d\'un exercice clos reste téléchargeable ('.get_class($result).')');

	}

	/** Refermé depuis l'affichage, l'exercice reçoit un message ; jamais rouvert, il garde le refus d'une requête fabriquée. */
	public function testReclose(): void {

		$eFinancialYear = $this->financialYearByYear('2025');

		$result = $this->runPage('doReclose', 'POST', ['id' => (string)$eFinancialYear['id']]);

		$this->assertTrue($result instanceof \FailAction, 'un exercice déjà refermé est refusé par un message ('.get_class($result).')');
		$this->assertEquals('financialYear\\FinancialYear::reclosedConcurrent', new \ReflectionProperty(\FailAction::class, 'fail')->getValue($result), 'celui de la refermeture');

		$result = $this->runPage('doReclose', 'POST', ['id' => (string)$this->financialYearByYear('2026')['id']]);

		$this->assertTrue($result instanceof \NotExpectedAction, 'un exercice jamais clos ne se referme pas ('.get_class($result).')');

	}

	public function testOpenAcceptsTheCheck(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->assertFalse($eFinancialYear->isClosed(), '2026 de F1 est ouvert');
		$this->assertTrue($eFinancialYear->acceptCheck(), 'l\'écran propose les gestes sur un exercice ouvert et terminé');

		$check = $this->getFileCheck($eFinancialYear);

		$result = $this->runPage('doToggleCheck', 'POST', ['id' => (string)$eFinancialYear['id'], 'checkKey' => $check['key'], 'verified' => '1']);

		$this->assertTrue($result instanceof \ReloadAction, 'la coche passe sur un exercice ouvert ('.get_class($result).')');
		$this->assertTrue(CheckLib::getByFinancialYear($eFinancialYear)->find(fn(Check $e) => $e['checkKey'] === $check['key'])->notEmpty(), 'la coche est enregistrée');

	}

	/**
	 * Clos par une autre requête après la lecture de la page : la garde relue sous le verrou de l'exercice refuse le
	 * geste par un message. La clôture concurrente s'écrit par le modèle, seul compte ici le statut qu'elle pose.
	 */
	public function testClosedSinceReadIsRefusedUnderLock(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->assertTrue($eFinancialYear->acceptCheck(), 'la page a lu un exercice ouvert');

		// Sans build() ni FinancialYearLib : la clôture concurrente n'est pas l'objet du test, seul compte le statut
		// qu'elle laisse, et la vraie clôture exigerait un exercice prêt à clore
		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-01-15 09:59:00']);

		$fail = NULL;

		try {
			ReconciliationLib::lockForCheck($eFinancialYear);
		} catch(\FailAction $e) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		$this->assertEquals('financialYear\\FinancialYear::checkClosed', $fail, 'le geste sur un exercice clos depuis la lecture est refusé par un message');

	}

	/**
	 * Un fichier refusé l'est avant le verrou de l'exercice : la requête ne laisse ni transaction ouverte ni pièce.
	 */
	public function testRefusedFileLeavesNoTransaction(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$this->addBankMovement($eFinancialYear);

		$check = $this->getFileCheck($eFinancialYear);
		$reference = $this->getFileReference($check);

		$stack = new \ReflectionProperty(\ModuleModel::class, 'dbTransactionStack');
		$before = $stack->getValue();
		$dossier = $this->getDossier($eFinancialYear);

		$result = $this->runPage('doReconcileFile', 'POST', ['id' => (string)$eFinancialYear['id'], 'checkKey' => $check['key'], 'reference' => $reference]);

		$this->assertTrue($result instanceof \FailAction, 'un envoi sans fichier est refusé ('.get_class($result).')');
		$this->assertEquals('financialYear\\File::fileInvalid', new \ReflectionProperty(\FailAction::class, 'fail')->getValue($result), 'par le contrôle du fichier');
		$this->assertEquals($before, $stack->getValue(), 'aucune transaction ne reste ouverte');
		$this->assertEquals($dossier, $this->getDossier($eFinancialYear), 'aucune pièce n\'est écrite');

	}

	/**
	 * Un apport en banque dans l'exercice, pour que son point bancaire ait un compte qui reçoive un relevé. Inséré
	 * par le modèle : l'exercice peut être clos, et le cas veut exactement cette pièce, que build() ne validerait que
	 * d'un formulaire posté.
	 */
	private function addBankMovement(FinancialYear $eFinancialYear): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_IMPORT_SELLING);

		foreach([['51200000', \journal\Operation::DEBIT], ['10100000', \journal\Operation::CREDIT]] as [$accountLabel, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'accountNumber' => substr($accountLabel, 0, 3),
				'accountLabel' => $accountLabel,
				'date' => $eFinancialYear['startDate'],
				'occurredAt' => $eFinancialYear['startDate'],
				'description' => 'Apport',
				'document' => 'A-1',
				'documentDate' => $eFinancialYear['startDate'],
				'amount' => 1000.00,
				'type' => $type,
				'number' => 4242,
				'hash' => $hash,
				'createdBy' => \user\ConnectionLib::getOnline(),
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	/**
	 * Le point des comptes bancaires : il reçoit un relevé par compte, et se coche quand il est à vérifier. Le décor de
	 * F1 doit en porter un, faute de quoi le cas ne prouverait rien.
	 */
	private function getFileCheck(FinancialYear $eFinancialYear): array {

		$checks = ClosingLib::getChecks($this->eStructure, $eFinancialYear, ClosingLib::getChecksData($this->eStructure, $eFinancialYear));

		foreach($checks as $check) {
			if(
				$check['key'] === ReconciliationLib::CHECK_BANK and
				in_array($check['status'], [ClosingLib::STATUS_INFO, ClosingLib::STATUS_WATCH])
			) {
				return $check;
			}
		}

		throw new \Exception('Exercice '.$eFinancialYear->getLabel().' de F1 sans point bancaire à vérifier : '.json_encode(array_map(fn(array $check) => $check['key'].'='.$check['status'], $checks)));

	}

	private function getFileReference(array $check): string {

		foreach(ReconciliationLib::getAccountLabels($check) as $accountLabel) {
			if($check['balances'][$accountLabel]['hasFile']) {
				return (string)$accountLabel;
			}
		}

		throw new \Exception('Point bancaire sans compte qui reçoive un relevé : '.json_encode($check['balances'] ?? NULL));

	}

	/** Ce que les gestes de l'écran écrivent : les coches, les montants confrontés, les pièces. */
	private function getDossier(FinancialYear $eFinancialYear): array {

		return [
			'check' => Check::model()->select('checkKey', 'signature')->whereFinancialYear($eFinancialYear)->sort('id')->getCollection()->getArrayCopy(),
			'reconciliation' => Reconciliation::model()->select('checkKey', 'accountLabel', 'amount')->whereFinancialYear($eFinancialYear)->sort('id')->getCollection()->getArrayCopy(),
			'file' => File::model()->select('type', 'reference', 'name', 'content')->whereFinancialYear($eFinancialYear)->sort('id')->getCollection()->getArrayCopy(),
		];

	}

	/**
	 * La page exécutée pour de vrai (`\Page::execute()`), avec la requête qu'un navigateur aurait posée. Le dépôt n'a
	 * pas de fichier envoyé : sur l'exercice clos, le refus tombe avant.
	 */
	private function runPage(string $action, string $method, array $input): \Action {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		// StructureLib::load() lit REQUEST('structure'), une écriture lit POST() et une lecture GET()
		[$_GET, $_POST, $_REQUEST] = [
			($method === 'GET') ? $input : [],
			($method === 'POST') ? $input : [],
			$input + ['structure' => (string)static::STRUCTURE],
		];

		ob_start();

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'financialYear/index:'.$action), new \stdClass());
		} catch(\Action $result) {
			return $result;
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

		throw new \Exception('financialYear/index:'.$action.' n\'a levé aucune action');

	}

}
?>
