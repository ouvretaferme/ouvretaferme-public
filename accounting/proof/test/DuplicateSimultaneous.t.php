<?php
namespace proof;

/**
 * Deux justificatifs écrits au même moment, chacun dans sa transaction, ne se voient pas : deux exemplaires de
 * la même pièce, lus par deux processus de la file, resteraient tous deux sans doublon, et la même dépense
 * s'enregistrerait deux fois. Le calcul se refait donc une fois l'écriture validée (`MatchLib::matchRelated()`).
 *
 * L'autre écriture est celle du produit, jouée puis annulée, dont une seconde connexion valide les valeurs après
 * que la transaction du cas a posé sa vue. Une seconde connexion ne voit que des lignes validées : le décor
 * s'écrit pour de bon, sur une structure du décor sans justificatif, et se retire à la fin de chaque cas.
 *
 * Deux lectures simultanées de justificatifs de la même recette bancaire s'interbloquent aussi : celle que MySQL
 * annule s'enregistre de nouveau, sans que le document soit relu (`ReadLib::save()`). L'interblocage est simulé
 * (`withFailures()`), il en faudrait deux processus pour un vrai.
 *
 * Lancement : dev/test package=proof file=DuplicateSimultaneous
 */
class DuplicateSimultaneousTest extends ProofFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** Ce qui reconnaît le décor de la classe, y compris celui qu'un processus tué aurait laissé. */
	const NAME = 'exemplaire-simultane';
	const THIRD_PARTY = 'Pépinière Zorelle Simultanée';

	private \Database $database;

	public function init(): void {

		parent::init();

		$this->database = new \Database('proof');
		$this->database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		$this->clean();

	}

	/**
	 * Les demandes à la file ne s'écrivent pas : validées, elles se mêleraient à celles d'un autre test de la
	 * structure, et leur retrait emporterait les siennes.
	 */
	public function setUp(): void {

		parent::setUp();

		\queue\QueueLib::setDiscard(TRUE);

		$this->setLockWait();

	}

	public function tearDown(): void {

		// En premier : coupée, la file le resterait pour les classes suivantes si un nettoyage levait
		\queue\QueueLib::setDiscard(FALSE);

		if($this->database->inTransaction()) {
			$this->database->rollBack();
		}

		try {
			parent::tearDown();
		} finally {
			$this->clean();
		}

	}

	/** Le plus ancien des deux exemplaires se valide le premier, puis le second : jamais zéro doublon, jamais deux. */
	public function testTwoReadingsAtOnceLeaveOneDuplicate(): void {

		$this->outsideTestTransaction(function() {

			foreach([[0, 1], [1, 0]] as $case => [$first, $last]) {

				$proofs = [$this->depositCopy(), $this->depositCopy()];
				$xml = $this->getFacturx('FX-70'.$case, self::THIRD_PARTY);

				$values = $this->getValuesWritten($proofs[$first], fn() => $this->read($proofs[$first], $xml));

				Proof::model()->beginTransaction();

				$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'aucun doublon au départ, et la vue de la transaction est posée');

				$this->writeElsewhere($proofs[$first], $values);

				$this->read($proofs[$last], $xml);

				$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'tant que la seconde lecture n\'est pas validée, elle ne voit pas la première');

				Proof::model()->commit();

				$this->assertEquals([NULL, $proofs[0]['id']], $this->getDuplicates($proofs), 'validé en dernier, l\'exemplaire '.($last + 1).' fait du second, et de lui seul, le doublon du premier');

			}

		});

	}

	/** Un justificatif déjà lu qui reçoit son tiers par la file pendant qu'un autre exemplaire se lit. */
	public function testThirdPartyMatchedDuringAReadingLeavesOneDuplicate(): void {

		$this->outsideTestTransaction(function() {

			$proofs = [$this->depositCopy(), $this->depositCopy()];

			// Sans date, et sous un autre nom : seul le tiers reconnu fait des deux la même facture
			$this->read($proofs[0], $this->getFacturx('FX-720', self::THIRD_PARTY.' SARL', NULL));

			// Hors du Lib : la création d'un tiers à l'écran le rapproche dans son propre geste, quand un import le
			// laisse à la file, ce que ce cas éprouve. build() n'aurait à vérifier que ce nom.
			$eThirdParty = new \thirdParty\ThirdParty(['name' => self::THIRD_PARTY]);
			\thirdParty\ThirdParty::model()->insert($eThirdParty);

			$values = $this->getValuesWritten($proofs[1], fn() => $this->read($proofs[1], $this->getFacturx('FX-720', self::THIRD_PARTY, NULL)));

			$this->assertEquals((string)$eThirdParty['id'], (string)$values['thirdParty'], 'la lecture reconnaît le tiers');

			Proof::model()->beginTransaction();

			$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'aucun doublon au départ, et la vue de la transaction est posée');

			$this->writeElsewhere($proofs[1], $values);

			MatchLib::matchCreatedThirdPartiesByTask(new \queue\Task([
				'reference' => static::STRUCTURE,
				'payload' => ['thirdParties' => [$eThirdParty['id']]],
			]));

			$this->assertTrue(Proof::model()->whereId($proofs[0])->whereThirdParty($eThirdParty)->exists(), 'la file pose le tiers sur le justificatif déjà lu');
			$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'tant que le tiers n\'est pas validé, il ne voit pas la lecture');

			Proof::model()->commit();

			$this->assertEquals([NULL, $proofs[0]['id']], $this->getDuplicates($proofs), 'le second exemplaire est le doublon du premier');

		});

	}

	/**
	 * Une lecture n'attend ni la ligne de sa structure ni celle d'une autre, qu'un geste à l'écran peut tenir
	 * longtemps, ni l'autre exemplaire en cours d'écriture : au-delà de l'attente admise par MySQL, elle serait
	 * perdue et le document relu.
	 */
	public function testReadingDoesNotWaitForAnotherWrite(): void {

		$this->outsideTestTransaction(function() {

			$proofs = [$this->depositCopy(), $this->depositCopy()];
			$xml = $this->getFacturx('FX-730', self::THIRD_PARTY);

			$values = $this->getValuesWritten($proofs[0], fn() => $this->read($proofs[0], $xml));

			$this->lockElsewhere(\structure\Structure::model(), [static::STRUCTURE, \structure\FixtureLib::F7]);
			$this->writeElsewhere($proofs[0], $values);

			$this->read($proofs[1], $xml);

			$this->assertEquals(Proof::READ, Proof::model()->whereId($proofs[1])->getValue('reading'), 'la lecture s\'écrit pendant que l\'autre transaction reste ouverte');

			$this->database->rollBack();

		});

	}

	/** Une écriture refusée par MySQL ne laisse ni transaction ouverte ni verrou : la file rejoue la lecture, qui passe. */
	public function testFailedWriteIsPlayedAgain(): void {

		$this->outsideTestTransaction(function() {

			$proofs = [$this->depositCopy(), $this->depositCopy()];
			$xml = $this->getFacturx('FX-740', self::THIRD_PARTY);

			$this->read($proofs[0], $xml);

			$this->lockElsewhere(Proof::model(), [$proofs[1]['id']]);

			$message = NULL;

			try {
				$this->read($proofs[1], $xml);
			} catch(\Exception $exception) {
				$message = $exception->getMessage();
			}

			$this->assertTrue(str_starts_with((string)$message, 'Proof reading write failed'), 'l\'écriture échoue sur le verrou de l\'autre connexion : '.$message);
			$this->assertFalse(Proof::model()->inTransaction(), 'sa transaction est fermée');

			$this->database->rollBack();

			// Lève au bout d'une seconde si l'écriture refusée tenait encore l'une des deux lignes
			$this->lockElsewhere(Proof::model(), [$proofs[0]['id'], $proofs[1]['id']]);
			$this->database->rollBack();

			$this->read($proofs[1], $xml);

			$this->assertEquals([NULL, $proofs[0]['id']], $this->getDuplicates($proofs), 'rejouée, la lecture s\'écrit et se voit le doublon');

		});

	}

	/**
	 * Le second calcul échoue sur un exemplaire que l'autre connexion tient. Hors d'un test, le geste reste
	 * validé et l'erreur part au journal. Sous la transaction d'un test, l'erreur remonte à celui qui la tient, et
	 * la transaction garde ce qu'il a écrit.
	 */
	public function testFailedSecondMatchUndoesOnlyItsOwnWrites(): void {

		$this->outsideTestTransaction(function() {

			$proofs = $this->readTwoNumbers();
			$write = fn() => $this->renumber($proofs[0]);

			$this->lockElsewhere(Proof::model(), [$proofs[1]['id']]);

			$this->getTransactionModel()->openTestTransaction();
			$this->setLockWait();

			$caught = NULL;

			try {
				$write();
			} catch(\Exception $exception) {
				$caught = $exception;
			}

			$this->assertTrue($caught instanceof \ModuleException, 'sous la transaction d\'un test, l\'erreur remonte');
			$this->assertTrue(Proof::model()->inTransaction(), 'la transaction du test tient encore');
			$this->assertEquals(ProofLib::getNumberKey('FX-751'), Proof::model()->whereId($proofs[0])->getValue('numberKey'), 'elle porte encore ce que le cas y a écrit');

			$this->getTransactionModel()->closeTestTransaction();

			$this->assertEquals(ProofLib::getNumberKey('FX-750'), Proof::model()->whereId($proofs[0])->getValue('numberKey'), 'et rien n\'en est validé');

			$this->assertError($write, message: 'Duplicates not matched again for proof #'.$proofs[0]['id'].' (ModuleException)');

			$this->assertFalse(Proof::model()->inTransaction(), 'hors d\'un test, la transaction du second calcul est fermée');
			$this->assertEquals(ProofLib::getNumberKey('FX-751'), Proof::model()->whereId($proofs[0])->getValue('numberKey'), 'et le geste reste validé');

		});

	}

	/** L'interblocage d'une écriture. */
	public function testDeadlockedWriteOfTheSecondMatchIsPlayedAgain(): void {

		$this->outsideTestTransaction(function() {

			$proofs = $this->readTwoNumbers();

			$this->withFailures(1, 1213, FALSE, fn() => $this->renumber($proofs[0]));

			$this->assertEquals([NULL, $proofs[0]['id']], $this->getDuplicates($proofs), 'rejoué, le second calcul signale le doublon');

		});

	}

	/** L'interblocage d'une lecture verrouillante. */
	public function testDeadlockedReadOfTheSecondMatchIsPlayedAgain(): void {

		$this->outsideTestTransaction(function() {

			$proofs = $this->readTwoNumbers();

			$this->withFailures(1, 1213, TRUE, fn() => $this->renumber($proofs[0]));

			$this->assertEquals([NULL, $proofs[0]['id']], $this->getDuplicates($proofs), 'rejoué, le second calcul signale le doublon');

		});

	}

	/** Un second interblocage de suite, et une attente dépassée dès la première fois : l'avertissement, et rien de plus. */
	public function testNothingElseOfTheSecondMatchIsPlayedAgain(): void {

		$this->outsideTestTransaction(function() {

			foreach([[2, 1213, 'DeadLockException'], [1, 1205, 'ModuleException']] as [$times, $code, $class]) {

				$proofs = $this->readTwoNumbers();

				$this->assertError(
					fn() => $this->withFailures($times, $code, FALSE, fn() => $this->renumber($proofs[0])),
					message: 'Duplicates not matched again for proof #'.$proofs[0]['id'].' ('.$class.')'
				);

				$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'le doublon n\'est pas signalé');

				$this->clean();

			}

		});

	}

	/**
	 * Une lecture que MySQL annule pendant son enregistrement s'enregistre sans relire le document, une lecture
	 * payée : deux fois de suite, ce que trois lecteurs sur la même recette bancaire se font subir.
	 */
	public function testDeadlockedReadingIsSavedWithoutReadingAgain(): void {

		$this->outsideTestTransaction(function() {

			foreach([[1, FALSE], [1, TRUE], [2, FALSE], [2, TRUE]] as $case => [$times, $isRead]) {

				$eProof = $this->depositCopy();
				$readings = 0;

				$this->withFailures($times, 1213, $isRead, function() use($eProof, $case, &$readings) {
					$this->read($eProof, $this->getFacturx('FX-76'.$case, self::THIRD_PARTY), $readings);
				}, isAtBegin: TRUE);

				$eProofRead = Proof::model()
					->select(['reading', 'number'])
					->whereId($eProof)
					->get();

				$this->assertEquals(1, $readings, 'le document est lu une seule fois');
				$this->assertEquals([Proof::READ, 'FX-76'.$case], [$eProofRead['reading'], $eProofRead['number']], 'sa lecture est enregistrée');
				$this->assertTrue(
					\company\ProofRegister::model()
						->whereStructure(static::STRUCTURE)
						->whereProof($eProof['id'])
						->whereReadNumber('FX-76'.$case)
						->exists(),
					'et le registre la connaît'
				);

			}

		});

	}

	/**
	 * Un interblocage qui ne cesse pas, ou une attente dépassée dès la première fois, rend la lecture à la file,
	 * transaction fermée et justificatif toujours en lecture.
	 */
	public function testReadingThatCannotBeSavedGoesBackToTheQueue(): void {

		$this->outsideTestTransaction(function() {

			foreach([[ReadLib::SAVE_REPLAYS + 1, 1213, 'DeadLockException'], [1, 1205, 'ModuleException']] as [$times, $code, $class]) {

				$eProof = $this->depositCopy();
				$message = NULL;

				$this->withFailures($times, $code, FALSE, function() use($eProof, &$message) {

					try {
						$this->read($eProof, $this->getFacturx('FX-770', self::THIRD_PARTY));
					} catch(\Exception $exception) {
						$message = $exception->getMessage();
					}

					$this->assertFalse(Proof::model()->inTransaction(), 'sa transaction est fermée');

				}, isAtBegin: TRUE);

				$this->assertEquals('Proof reading write failed ('.$class.')', $message, 'l\'échec remonte à la file, sans citer ce qui a été lu');
				$this->assertEquals(Proof::READING, Proof::model()->whereId($eProof)->getValue('reading'), 'le justificatif attend toujours sa lecture');

			}

		});

	}

	/** Dans la transaction d'un appelant, l'interblocage a défait aussi ses écritures : l'erreur remonte jusqu'à lui. */
	public function testDeadlockedReadingInsideATransactionIsNotPlayedAgain(): void {

		$this->outsideTestTransaction(function() {

			$eProof = $this->depositCopy();
			$message = NULL;

			$this->withFailures(1, 1213, FALSE, function() use($eProof, &$message) {

				Proof::model()->beginTransaction();

				try {
					$this->read($eProof, $this->getFacturx('FX-780', self::THIRD_PARTY));
				} catch(\Exception $exception) {
					$message = $exception->getMessage();
				}

			}, isAtBegin: TRUE);

			$this->assertEquals('Proof reading write failed (DeadLockException)', $message, 'l\'erreur remonte');
			$this->assertEquals(Proof::READING, Proof::model()->whereId($eProof)->getValue('reading'), 'et rien n\'est enregistré');

		});

	}

	/** Deux justificatifs lus sous deux numéros, donc deux pièces, jusqu'à `renumber()`. */
	private function readTwoNumbers(): array {

		$proofs = [$this->depositCopy(), $this->depositCopy()];

		$this->read($proofs[0], $this->getFacturx('FX-750', self::THIRD_PARTY));
		$this->read($proofs[1], $this->getFacturx('FX-751', self::THIRD_PARTY));

		$this->assertEquals([NULL, NULL], $this->getDuplicates($proofs), 'deux numéros, donc deux pièces');

		return $proofs;

	}

	/** Donne au premier le numéro du second, entre les deux calculs : le second est seul à trouver l'autre exemplaire. */
	private function renumber(Proof $eProof): void {

		Proof::model()->beginTransaction();

			MatchLib::matchRelated($eProof);

			// Hors du Lib, qui referait le premier calcul
			Proof::model()->update($eProof, ['numberKey' => ProofLib::getNumberKey('FX-751')]);

		Proof::model()->commit();

	}

	/**
	 * Joue `$run` sur une connexion dont les `$times` premières lectures, ou écritures, qui suivent la validation
	 * échouent, ou qui suivent l'ouverture de la transaction avec `$isAtBegin`. MySQL lève lui-même l'erreur
	 * (`SIGNAL`), que le cadriciel traite comme une vraie.
	 */
	private function withFailures(int $times, int $code, bool $isRead, \Closure $run, bool $isAtBegin = FALSE): void {

		$database = new class($times, $code, $isRead, $isAtBegin) extends \Database {

			private bool $isFailing = FALSE;

			public function __construct(public int $times, private int $code, private bool $isRead, private bool $isAtBegin) {
				parent::__construct('proof');
			}

			#[\Override]
			public function beginTransaction(): bool {
				$this->isFailing = ($this->isFailing or $this->isAtBegin);
				return parent::beginTransaction();
			}

			#[\Override]
			public function commit(): bool {
				$this->isFailing = TRUE;
				return parent::commit();
			}

			#[\Override]
			public function exec($statement, bool $hasRows = FALSE): int {
				return parent::exec($this->isRead ? $statement : $this->fail($statement), $hasRows);
			}

			#[\Override]
			public function select($statement, ...$options) {
				return parent::select($this->isRead ? $this->fail($statement) : $statement, ...$options);
			}

			private function fail(string $statement): string {

				if($this->isFailing === FALSE or $this->times === 0) {
					return $statement;
				}

				$this->times--;

				return 'SIGNAL SQLSTATE \'HY000\' SET MYSQL_ERRNO = '.$this->code.', MESSAGE_TEXT = \'erreur du test\'';

			}

		};

		$property = new \ReflectionProperty(\ModuleModel::class, 'db');
		$connections = $property->getValue();

		$property->setValue(NULL, [array_search(Proof::model()->pdo(), $connections, TRUE) => $database] + $connections);

		try {
			$run();
		} finally {
			\ModuleModel::rollBackEverything();
			$property->setValue(NULL, $connections);
		}

		$this->assertEquals(0, $database->times, 'l\'échec voulu a eu lieu');

	}

	private function depositCopy(): Proof {
		return $this->depositOk(name: self::NAME.'.pdf');
	}

	/** `$readings` compte les lectures du document. */
	private function read(Proof $eProof, string $xml, int &$readings = 0): void {

		ReadLib::treatByTask(
			new \queue\Task(['reference' => static::STRUCTURE, 'element' => $eProof['id'], 'tries' => 0, 'payload' => NULL]),
			facturx: function() use($xml, &$readings) {
				$readings++;
				return $xml;
			},
			company: fn() => NULL
		);

	}

	/** Le doublon que porte chaque exemplaire, dans l'ordre de leur dépôt. */
	private function getDuplicates(array $proofs): array {

		return array_map(
			fn(Proof $eProof) => Proof::model()->select('duplicateOf')->whereId($eProof)->get()['duplicateOf']['id'] ?? NULL,
			$proofs
		);

	}

	private static function getTable(\ModuleModel $m): string {
		return '`'.$m->getDatabase().'`.`'.$m->getTable().'`';
	}

	/** Des lignes tenues par la seconde connexion jusqu'à son `rollBack()`. */
	private function lockElsewhere(\ModuleModel $m, array $ids): void {

		$this->database->beginTransaction();
		$this->database->query('SELECT id FROM '.self::getTable($m).' WHERE id IN ('.implode(', ', array_map(intval(...), $ids)).') FOR UPDATE')->fetchAll();

	}

	/** Les colonnes que `$write` change sur le justificatif, jouée puis annulée. */
	private function getValuesWritten(Proof $eProof, \Closure $write): array {

		$query = 'SELECT * FROM '.self::getTable(Proof::model()).' WHERE id = '.(int)$eProof['id'];

		Proof::model()->beginTransaction();

		$before = Proof::model()->pdo()->query($query)->fetchAll(\PDO::FETCH_ASSOC)[0];
		$write();
		$after = Proof::model()->pdo()->query($query)->fetchAll(\PDO::FETCH_ASSOC)[0];

		Proof::model()->rollBack();

		return array_diff_assoc($after, $before);

	}

	// Hors du Lib, qui écrirait sur la connexion du cas, et validé aussitôt hors d'une transaction : ce sont les valeurs que le produit vient d'écrire
	private function writeElsewhere(Proof $eProof, array $values): void {

		$sets = [];

		foreach($values as $property => $value) {
			$sets[] = '`'.$property.'` = '.(($value === NULL) ? 'NULL' : $this->database->quote((string)$value));
		}

		$this->database->exec('UPDATE '.self::getTable(Proof::model()).' SET '.implode(', ', $sets).' WHERE id = '.(int)$eProof['id']);

	}

	/** Une seconde d'attente sur un verrou, que l'ouverture de la transaction d'un test porte à plusieurs minutes. */
	private function setLockWait(): void {
		$this->getTransactionModel()->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
	}

	// Hors des Libs : la suppression d'un justificatif lu le mettrait à la corbeille, et garderait ses traces
	private function clean(): void {

		\thirdParty\ThirdParty::model()
			->whereName(self::THIRD_PARTY)
			->delete();

		$cProof = Proof::model()
			->select('id')
			->whereFileName('LIKE', self::NAME.'%')
			->getCollection();

		if($cProof->empty()) {
			return;
		}

		Suggestion::model()->whereProof('IN', $cProof)->delete();
		File::model()->whereProof('IN', $cProof)->delete();
		\securing\Log::model()->whereProof('IN', $cProof)->delete();
		\company\ProofRegister::model()->whereStructure(static::STRUCTURE)->whereProof('IN', $cProof->getIds())->delete();
		Proof::model()->whereId('IN', $cProof)->delete();

	}

	private function getFacturx(string $number, string $seller, ?string $date = '20261201'): string {

		return '<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="'.\invoicing\CiiReadLib::RSM.'" xmlns:ram="'.\invoicing\CiiReadLib::RAM.'" xmlns:udt="'.\invoicing\CiiReadLib::UDT.'">
	<rsm:ExchangedDocument><ram:ID>'.$number.'</ram:ID><ram:TypeCode>380</ram:TypeCode>'.(($date === NULL) ? '' : '<ram:IssueDateTime><udt:DateTimeString format="102">'.$date.'</udt:DateTimeString></ram:IssueDateTime>').'</rsm:ExchangedDocument>
	<rsm:SupplyChainTradeTransaction>
		<ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>'.$seller.'</ram:Name></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>
		<ram:ApplicableHeaderTradeSettlement><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>42.00</ram:GrandTotalAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement>
	</rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>';

	}

}
?>
