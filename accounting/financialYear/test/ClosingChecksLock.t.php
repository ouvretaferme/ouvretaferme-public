<?php
namespace financialYear;

/**
 * La clôture juge ses refus une fois l'exercice verrouillé : ce qu'un autre geste enregistre pendant qu'elle attend ce
 * verrou la fait refuser. La refermeture relit de même la liste des exercices.
 *
 * Tout se joue sur une seule connexion. L'écriture concurrente entre au moment où le verrou rend la ligne
 * (`getWaiting()`), ou avant l'appel quand c'est la mémoire de la requête qui a vieilli : les cas prouvent que les refus
 * se jugent après le verrou, pas que la clôture l'attend.
 *
 * Le cas du 108 fait exception : une seconde connexion y valide son écriture pour de vrai, retirée après chaque cas.
 *
 * Sur F7, exercice 2026 : premier exercice, sans écriture ni cahier de caisse.
 *
 * Lancement : dev/test package=financialYear file=ClosingChecksLock
 */
class ClosingChecksLockTest extends \cash\RegisterFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F7;

	/** Le libellé des lignes validées par une seconde connexion, que le rollback du test ne couvre pas. */
	private const DESCRIPTION_COMMITTED = 'Apport validé par une seconde connexion';

	private \user\User $eUserInitial;

	public function init(): void {

		parent::init();

		// Ce qu'un lancement tué avant son tearDown() a laissé
		$this->deleteCommitted();

	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-02-01 10:00:00');

		// createdBy est un SPECIAL(user) : l'archive date son geste de l'utilisateur connecté
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->setAdminOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

		$this->deleteCommitted();

	}

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => $this->createMethod());
	}

	/**
	 * Une écriture au compte 471 en comptabilité, un brouillard de caisse au livre des recettes, où un 471 avertit sans
	 * refuser : enregistrés pendant l'attente du verrou, ils refusent la clôture.
	 */
	public function testWrittenDuringTheWaitRefuses(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->getLabel($accountingMode, $hasVat);
			$eFinancialYear = $this->getFinancialYear($accountingMode, $hasVat);

			$this->assertEquals($hasVat, $this->eStructure->conf()['hasVat'], $label.'contrôle du décor, l\'assujettissement est posé');

			if($eFinancialYear->isCashReceipts()) {

				$eRegister = $this->getRegister();
				$eCash = new \cash\Cash();

				$this->assertTrue(\cash\CashLib::countDraft($eFinancialYear['startDate'], $eFinancialYear['endDate'])->empty(), $label.'contrôle du décor, aucun brouillard');

				$this->assertCloseRefused($this->getWaiting($eFinancialYear, function() use($eRegister, &$eCash) {
					$eCash = $this->insertDraft($eRegister);
				}), ['notClosedCashDraft'], $label);

				\cash\Cash::model()->delete($eCash);

			} else {

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

				$this->assertEquals([], \journal\OperationLib::getWaitingAccountValues($eFinancialYear), $label.'contrôle du décor, aucun compte d\'attente');

				$this->assertCloseRefused($this->getWaiting($eFinancialYear, fn() => $this->insertWaitingAccount($eFinancialYear, $hash)), ['notClosedWaitingAccount'], $label);

				$this->assertEquals([NULL, NULL], \journal\OperationLib::getByHash($hash)->makeArray(fn(\journal\Operation $eOperation) => $eOperation['number']), $label.'les deux lignes de l\'écriture restent sans numéro');

				\journal\Operation::model()->whereHash($hash)->delete();

			}

		});

	}

	/** L'exercice d'avant rouvert pendant l'attente du verrou : la liste des exercices gardée en mémoire le dit encore clos. */
	public function testPreviousYearReopenedDuringTheWaitRefuses(): void {

		$eFinancialYearPrevious = $this->insertPreviousClosed();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYearPrevious) {

			$label = $this->getLabel($accountingMode, $hasVat);
			$eFinancialYear = $this->getFinancialYear($accountingMode, $hasVat);

			$this->assertTrue(FinancialYearLib::getPreviousNotClosed($eFinancialYear)->empty(), $label.'contrôle du décor, l\'exercice d\'avant est lu clos');

			// La réouverture concurrente, sans le Lib, qui viderait la mémoire de ce processus : seul compte ici le statut écrit
			FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::OPEN]);

			$this->assertCloseRefused($eFinancialYear, ['notClosedPreviousFinancialYear'], $label);

			FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::CLOSE]);

		});

	}

	/**
	 * Les dettes à plus d'un an saisies pendant l'attente du verrou, au-dessus de celles du bilan : l'exercice lu par la
	 * page n'en porte pas. Le livre des recettes n'a pas de bilan, et rien n'y dépend de l'assujettissement.
	 */
	public function testDebtTermEnteredDuringTheWaitRefuses(): void {

		$eFinancialYear = $this->getFinancialYear(FinancialYear::ACCOUNTING, TRUE);

		$this->assertEquals(NULL, $eFinancialYear['debtBeyondOneYear'], 'contrôle du décor, rien n\'est saisi');

		// La saisie concurrente, sans build(), qui la refuserait au-dessus du bilan : une dette soldée depuis la saisie
		// laisse cet état, et seul compte ici ce que la clôture en lit
		FinancialYear::model()->update($eFinancialYear, ['debtBeyondOneYear' => 100.0]);

		$this->assertCloseRefused($eFinancialYear, ['notClosedDebtBeyondOneYear'], '');

	}

	/**
	 * Un apport au 108 qu'une autre connexion valide pendant les contrôles, dont la première lecture a figé l'instantané :
	 * il resterait sans numéro, et hors du virement du compte de l'exploitant au capital. L'instantané du test, ouvert dès
	 * son décor, tient lieu de celui des contrôles. Au réel seulement, la clôture au livre des recettes ne vire rien, et
	 * rien n'y dépend de l'assujettissement.
	 */
	public function testOwnerEntryCommittedDuringTheChecksIsTransferred(): void {

		// Sans build() : la clôture ne vire le 108 qu'en entreprise individuelle, et le formulaire figerait d'autres champs
		FinancialYear::model()->update($this->getFinancialYear(FinancialYear::ACCOUNTING, TRUE), ['legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL]);

		$eFinancialYear = FinancialYearLib::getById($this->financialYearByYear('2026')['id']);
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		// Ce qu'une page charge en s'ouvrant : la clôture y lit la tenue de l'exercice
		$this->eStructure['eFinancialYear'] = $eFinancialYear;

		$this->commitContribution($eFinancialYear, $hash);

		$this->assertEquals([0, 0.0], [\journal\Operation::model()->whereHash($hash)->count(), \journal\OperationLib::getMembersAccountValue($eFinancialYear)], 'contrôle du décor, l\'instantané du test ne voit pas l\'apport');

		$fw = new \FailWatch();

		$this->assertTrue(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYear), 'la clôture passe, lu '.json_encode($fw->get()));
		$this->assertEquals([1, 1], \journal\Operation::model()->select('number')->whereHash($hash)->getColumn('number'), 'l\'apport est numéroté');
		$this->assertEquals([500.0], array_map(floatval(...), \journal\Operation::model()->select('amount')->whereFinancialYear($eFinancialYear)->whereAccountLabel('LIKE', \account\AccountSetting::CAPITAL_CLASS.'%')->getColumn('amount')), 'le virement au capital le contient');
		$this->assertEquals(0.0, \journal\OperationLib::getMembersAccountValue($eFinancialYear, lock: TRUE), 'le 108 est soldé');

	}

	/** Les dates ou la tenue changées pendant l'attente du verrou : la page a montré les contrôles d'un autre exercice. */
	public function testChangedDuringTheWaitRefuses(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach([
				'startDate' => '2026-02-01',
				'endDate' => '2026-11-30',
				'accountingMode' => match($accountingMode) {
					FinancialYear::ACCOUNTING => FinancialYear::CASH_RECEIPTS,
					FinancialYear::CASH_RECEIPTS => FinancialYear::ACCOUNTING,
				},
			] as $property => $value) {

				$eFinancialYear = $this->getFinancialYear($accountingMode, $hasVat);
				$valueRead = $eFinancialYear[$property];

				// Le formulaire de l'exercice, ouvert ailleurs, sans son build() : seul compte ici ce que la clôture relit
				FinancialYear::model()->update($eFinancialYear, [$property => $value]);

				$this->assertCloseRefused($eFinancialYear, ['notClosedChanged'], $this->getLabel($accountingMode, $hasVat).$property.', ');

				FinancialYear::model()->update($eFinancialYear, [$property => $valueRead]);

			}

		});

	}

	/** L'exercice supprimé pendant l'attente du verrou : la clôture doterait ses biens sur un exercice qui n'existe plus. */
	public function testDeletedDuringTheWaitRefusesInAccounting(): void {
		$this->assertDeletedRefused(FinancialYear::ACCOUNTING);
	}

	public function testDeletedDuringTheWaitRefusesInCashReceipts(): void {
		$this->assertDeletedRefused(FinancialYear::CASH_RECEIPTS);
	}

	/**
	 * L'exercice d'avant rouvert pendant l'attente d'une refermeture. Au livre des recettes, il la fait refuser. En
	 * comptabilité, aucun contrôle de la refermeture ne juge les exercices d'avant : le cas lit la liste que ses contrôles
	 * ont eue en mémoire, une écriture au compte 471 les faisant refuser.
	 */
	public function testPreviousYearReopenedDuringTheRecloseIsRead(): void {

		$eFinancialYearPrevious = $this->insertPreviousClosed();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eFinancialYearPrevious) {

			$label = $this->getLabel($accountingMode, $hasVat);
			$eFinancialYear = $this->getFinancialYear($accountingMode, $hasVat);

			// L'état que laisse une clôture rouverte, sans ses écritures ni ses archives
			FinancialYear::model()->update($eFinancialYear, ['closeDate' => '2027-01-20']);

			$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);
			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

			$this->insertWaitingAccount($eFinancialYear, $hash);

			$this->assertTrue(FinancialYearLib::getPreviousNotClosed($eFinancialYear)->empty(), $label.'contrôle du décor, l\'exercice d\'avant est lu clos');

			// La réouverture concurrente, sans le Lib, qui viderait la mémoire de ce processus : seul compte ici le statut écrit
			FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::OPEN]);

			$fw = new \FailWatch();
			$thrown = NULL;

			try {
				ClosingLib::reclose($eFinancialYear);
			} catch(\FailAction $action) {
				$thrown = $action->getMessage();
			}

			$this->assertEquals($eFinancialYear->isCashReceipts() ? [NULL, ['FinancialYear::notClosedPreviousFinancialYear']] : ['financialYear\FinancialYear::reclose.check', []], [$thrown, array_column($fw->get(), 1)], $label.'la refermeture est refusée');
			$this->assertEquals([$eFinancialYearPrevious['id']], FinancialYearLib::getPreviousNotClosed($eFinancialYear)->getIds(), $label.'l\'exercice d\'avant est lu rouvert');
			$this->assertEquals(FinancialYear::OPEN, FinancialYear::model()->whereId($eFinancialYear)->getValue('status'), $label.'l\'exercice reste rouvert');

			\journal\Operation::model()->whereHash($hash)->delete();
			FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::OPEN, 'closeDate' => NULL]);
			FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::CLOSE]);

		});

	}

	/** Tous les refus se disent d'un coup, dans l'ordre où la page les a toujours donnés. */
	public function testEveryRefusalIsToldInOrder(): void {

		$eFinancialYearPrevious = $this->insertPreviousClosed();
		FinancialYear::model()->update($eFinancialYearPrevious, ['status' => FinancialYear::OPEN]);

		$this->insertWaitingAccount($this->financialYearByYear('2026'), \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE));
		$this->insertDraft($this->getRegister());

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->assertCloseRefused(
				$this->getFinancialYear($accountingMode, $hasVat),
				match($accountingMode) {
					FinancialYear::ACCOUNTING => ['notClosedPreviousFinancialYear', 'notClosedWaitingAccount', 'notClosedCashRegister'],
					FinancialYear::CASH_RECEIPTS => ['notClosedPreviousFinancialYear', 'notClosedCashDraft'],
				},
				$this->getLabel($accountingMode, $hasVat)
			);

		});

	}

	private function assertCloseRefused(FinancialYear $eFinancialYear, array $refusals, string $label): void {

		$nArchive = Archive::model()->whereFinancialYear($eFinancialYear)->count();
		$stack = $this->getTransactionStack();

		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYear), $label.'la clôture est refusée');

		$this->assertEquals(
			array_map(fn(string $refusal) => 'FinancialYear::'.$refusal, $refusals),
			array_column($fw->get(), 1),
			$label.'pour ce que le cas pose, et rien d\'autre'
		);

		$eFinancialYearAfter = FinancialYear::model()
			->select(['status', 'closeDate'])
			->whereId($eFinancialYear)
			->get();

		$this->assertEquals([FinancialYear::OPEN, NULL], [$eFinancialYearAfter['status'], $eFinancialYearAfter['closeDate']], $label.'l\'exercice reste ouvert, sans date de clôture');
		$this->assertEquals($nArchive, Archive::model()->whereFinancialYear($eFinancialYear)->count(), $label.'sans archive');
		$this->assertEquals($stack, $this->getTransactionStack(), $label.'la transaction de la clôture est refermée, et elle seule');

	}

	/** Un cas par tenue, l'exercice ne se supprimant qu'une fois. Rien n'y dépend de l'assujettissement. */
	private function assertDeletedRefused(string $accountingMode): void {

		$eFinancialYear = $this->getFinancialYear($accountingMode, TRUE);
		$stack = $this->getTransactionStack();

		// La suppression concurrente, sans le Lib, qui viderait la mémoire de ce processus : seule compte ici la ligne absente
		FinancialYear::model()->delete($eFinancialYear);

		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYear), 'la clôture est refusée');
		$this->assertEquals(['FinancialYear::notClosedChanged'], array_column($fw->get(), 1), 'la page est à recharger');
		$this->assertEquals(0, Archive::model()->whereFinancialYear($eFinancialYear)->count(), 'sans archive');
		$this->assertEquals($stack, $this->getTransactionStack(), 'la transaction de la clôture est refermée, et elle seule');

	}

	/** L'exercice lu par la page, qui joue `$write` quand la relecture sous verrou lui reporte son statut. */
	private function getWaiting(FinancialYear $eFinancialYear, \Closure $write): FinancialYear {

		$eFinancialYearWaiting = new class($eFinancialYear->getArrayCopy()) extends FinancialYear {

			public ?\Closure $write = NULL;

			public function offsetSet(mixed $key, mixed $value): void {

				parent::offsetSet($key, $value);

				if($key === 'status' and $this->write !== NULL) {

					$write = $this->write;
					$this->write = NULL;

					$write();

				}

			}

		};

		$eFinancialYearWaiting->write = $write;

		return $eFinancialYearWaiting;

	}

	private function getFinancialYear(string $accountingMode, bool $hasVat): FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->applyRegime($eFinancialYear, $accountingMode, $hasVat);

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	/** Un cahier ouvert au premier jour de l'exercice, le même pour les deux assujettissements. */
	private function getRegister(): \cash\Register {
		return $this->once('register', fn() => $this->createRegister('2026-01-01', 100.0));
	}

	private function getLabel(string $accountingMode, bool $hasVat): string {
		return $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').' : ';
	}

	private function getTransactionStack(): int {
		return array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack'));
	}

	/** Sans build() ni OperationLib : seule compte la ligne telle qu'un import ou une autre page l'a enregistrée. */
	private function insertWaitingAccount(FinancialYear $eFinancialYear, string $hash): void {

		foreach([
			['471', '47100000', \journal\Operation::DEBIT],
			['512', '51200000', \journal\Operation::CREDIT],
		] as [$accountNumber, $accountLabel, $type]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
				'accountNumber' => $accountNumber,
				'accountLabel' => $accountLabel,
				'date' => '2026-03-16',
				'occurredAt' => '2026-03-16',
				'description' => 'Paiement à identifier',
				'document' => 'PIECE-1',
				'documentDate' => '2026-03-16',
				'amount' => 10.0,
				'type' => $type,
				'hash' => $hash,
			]);

			\journal\Operation::model()->insert($eOperation);

		}

	}

	/**
	 * L'apport de 500,00, validé par une autre connexion. Hors du Lib, qui écrirait dans la transaction du test au lieu de
	 * valider ailleurs.
	 */
	private function commitContribution(FinancialYear $eFinancialYear, string $hash): void {

		$mOperation = \journal\Operation::model();

		$database = new \Database('journal');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		$values = [];

		foreach([
			['512', '51200000', \journal\Operation::DEBIT],
			['108', '10800000', \journal\Operation::CREDIT],
		] as [$accountNumber, $accountLabel, $type]) {
			$values[] = '('.implode(', ', array_map(fn($value) => $database->quote((string)$value), [
				$hash, $eFinancialYear['id'], $accountNumber, $accountLabel, '2026-03-16', '2026-03-16', self::DESCRIPTION_COMMITTED, 'PIECE-1', '2026-03-16', 500.0, $type, '2026-03-16 10:00:00', '2026-03-16 10:00:00',
			])).')';
		}

		// Une seule requête, donc une seule transaction : les deux lignes sont validées ensemble
		$database->exec('INSERT INTO `'.$mOperation->getDatabase().'`.`'.$mOperation->getTable().'` (hash, financialYear, accountNumber, accountLabel, date, occurredAt, description, document, documentDate, amount, type, createdAt, updatedAt) VALUES '.implode(', ', $values));

	}

	private function deleteCommitted(): void {

		// Hors du Lib : une ligne numérotée est intangible pour OperationLib::delete()
		\journal\Operation::model()
			->whereDescription(self::DESCRIPTION_COMMITTED)
			->delete();

	}

	/** Sans build() ni le Lib du brouillard : seule compte la ligne en brouillard, quelle que soit la saisie qui l'a laissée. */
	private function insertDraft(\cash\Register $eRegister): \cash\Cash {

		$eCash = new \cash\Cash([
			'register' => $eRegister,
			'date' => '2026-06-15',
			'type' => \cash\Cash::CREDIT,
			'source' => \cash\Cash::OTHER,
			'amountIncludingVat' => 12.5,
			'status' => \cash\Cash::DRAFT,
		]);

		\cash\Cash::model()->insert($eCash);

		return $eCash;

	}

	/** L'exercice 2025, clos, dans la tenue et le régime de 2026. */
	private function insertPreviousClosed(): FinancialYear {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : la règle d'ouverture refuse un exercice posé avant un exercice déjà tenu, et la clôture qui le
		// daterait n'est pas ce que le cas éprouve
		$eFinancialYearPrevious = new FinancialYear([
			'startDate' => '2025-01-01',
			'endDate' => '2025-12-31',
			'status' => FinancialYear::CLOSE,
			'closeDate' => '2026-02-01',
		] + $eFinancialYear->extracts(['taxSystem', 'plan', 'accountingMode', 'accountingType', 'legalCategory']));

		FinancialYear::model()->insert($eFinancialYearPrevious);
		FinancialYearLib::deleteCache($this->eStructure);

		return $eFinancialYearPrevious;

	}

}
?>
