<?php
namespace proof;

/**
 * La façade de la lecture (`ReaderLib`) : ce que devient un justificatif quand aucune lecture n'est déclarée.
 * Le Factur-X se lit toujours, tout autre justificatif devient illisible à sa première lecture sans que la tâche
 * lève, et une relance de l'administration le rend à l'état qu'il avait. Avec une lecture, les écritures d'un exercice
 * créé depuis la tâche d'avant sont proposées aussi. Un justificatif supprimé pendant sa lecture la termine sans rien écrire.
 *
 * Lancement : dev/test package=proof file=Reader
 */
class ReaderTest extends ProofFixtureTest {

	const DATE = '2026-10-15 10:00:00';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::DATE);

	}

	/** Sans lecture déclarée, chaque geste lève sous un code autre que 400. */
	public function testTheGesturesRaiseWithoutReader(): void {

		$this->withoutReader(function() {

			$this->assertFalse(ReaderLib::exists());

			$gestures = [
				'read' => fn() => ReaderLib::read([['%PDF-1.4', 'application/pdf']], NULL, \structure\Structure::getConnected(), \Clock::timestamp() + 60),
				'secure' => fn() => ReaderLib::secure([], '', ['labels' => [], 'amounts' => []], NULL, '2026-10-15', '2026-10-15'),
			];

			foreach($gestures as $operation => $gesture) {

				try {
					$gesture();
					$this->assertTrue(FALSE, $operation.' lève');
				} catch(ReaderMissingException $exception) {
					$this->assertEquals(500, $exception->getCode(), $operation.' : une installation mal câblée, pas une donnée refusée');
				}

			}

		});

	}

	/**
	 * Sans lecture, la première lecture d'un justificatif qui n'est pas un Factur-X le rend illisible, sans
	 * lever : la tâche ne repart pas jusqu'au dernier essai, et la saisie se fait à la main.
	 */
	public function testAFirstReadingWithoutReaderIsUnreadable(): void {

		$eProof = $this->depositOk();

		$this->withoutReader(function() use ($eProof) {
			$this->treat($eProof, fn() => NULL);
		});

		$eProof = $this->reload($eProof);

		$this->assertEquals(Proof::UNREADABLE, $eProof['reading'], 'illisible');
		$this->assertTrue($eProof['readAt'] !== NULL, 'la lecture a eu lieu');

	}

	/** Sans lecture, un Factur-X se lit dans son XML, comme avec elle. */
	public function testAFacturxIsReadWithoutReader(): void {

		$eProof = $this->depositOk();

		$this->withoutReader(function() use ($eProof) {
			$this->treat($eProof, fn() => $this->getFacturx());
		});

		$eProof = $this->reload($eProof);

		$this->assertEquals(Proof::READ, $eProof['reading'], 'lu');
		$this->assertEquals('FX-7', $eProof['number'], 'son numéro');
		$this->assertEquals(42.00, $eProof['amount'], 'son total');

	}

	/**
	 * Sans lecture, une relance de l'administration sur un justificatif lu ne le rend pas illisible : il
	 * reprend l'état qu'il avait, comme une relance refusée, et rien de ce qu'il porte ne change.
	 */
	public function testARelaunchWithoutReaderKeepsThePreviousState(): void {

		$eProof = $this->depositOk();

		$this->treat($eProof, fn() => $this->getFacturx());

		$eProof = $this->reload($eProof);

		if($this->assertDecorPresent($eProof['reading'] === Proof::READ, 'le justificatif lu une première fois par son Factur-X') === FALSE) {
			return;
		}

		ReadLib::pushAgain(\structure\StructureLib::getById($this->eStructure['id']), $eProof);

		$eTask = $this->getTask($eProof);

		if($this->assertDecorPresent($eTask->notEmpty() and $eTask['payload']['again'] === TRUE, 'une relance en file') === FALSE) {
			return;
		}

		$this->withoutReader(function() use ($eTask) {
			ReadLib::treatByTask($eTask, facturx: fn() => NULL, company: fn() => NULL);
		});

		$eProofAfter = $this->reload($eProof);

		$this->assertEquals(Proof::READ, $eProofAfter['reading'], 'le justificatif reprend son état d\'avant');
		$this->assertEquals($eProof['readAt'], $eProofAfter['readAt'], 'sans nouvelle lecture écrite');
		$this->assertEquals([$eProof['number'], $eProof['amount']], [$eProofAfter['number'], $eProofAfter['amount']], 'ni valeur changée');

	}

	/**
	 * Une lecture déclarée, posée ici par réflexion pour ne dépendre d'aucun package : `exists()` la voit, et
	 * chaque geste lui passe ses arguments et rend sa réponse.
	 */
	public function testAReaderDeclared(): void {

		$this->withReader([
			'read' => fn(array $contents, ?string $textKept, \structure\Structure $eStructure, int $deadline) => ['text' => $textKept, 'values' => NULL],
			'secure' => fn(array $values, string $text, array $witnesses, ?string $nameOfficial, string $today, string $deposit) => [$values + ['date' => $deposit], [Proof::DATE]],
		], function() {

			$this->assertTrue(ReaderLib::exists(), 'une lecture est déclarée');
			$this->assertEquals(['text' => 'Texte gardé', 'values' => NULL], ReaderLib::read([], 'Texte gardé', $this->eStructure, 0), 'read() rend la réponse de la lecture');
			$this->assertEquals([['amount' => 16.88, 'date' => '2026-10-01'], [Proof::DATE]], ReaderLib::secure(['amount' => 16.88], '', ['labels' => [], 'amounts' => []], NULL, '2026-10-15', '2026-10-01'), 'secure() aussi, jour du dépôt compris');

		});

	}

	/**
	 * La lecture propose les écritures dès qu'elle enregistre ses valeurs, sur les exercices que la file garde en mémoire
	 * d'une tâche à l'autre : celui qu'une page a créé entre les deux compte aussi.
	 */
	public function testTheReadingProposesFromAFinancialYearCreatedSince(): void {

		$amount = random_int(1000000, 9999999) / 100;

		$eProof = $this->depositOk();
		$hash = $this->createOperationGroup($amount, 'Achat du nouvel exercice', '2026-10-03');

		// Ce que la tâche d'avant a laissé : les exercices de la structure sans celui du décor, qui n'existait pas encore
		$cFinancialYearRead = \financialYear\FinancialYearLib::getAll()->find(fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear->is($this->getFinancialYear()) === FALSE);
		new \ReflectionProperty(\financialYear\FinancialYearLib::class, 'cAllByStructure')->setValue(NULL, [$this->eStructure['id'] => $cFinancialYearRead]);

		$values = [
			'nature' => Proof::RECEIPT, 'number' => NULL, 'date' => '2026-10-01', 'dueDate' => NULL,
			'seller' => NULL, 'buyer' => NULL,
			'amount' => $amount, 'currency' => 'EUR', 'vatByRate' => NULL, 'autoLiquidation' => NULL,
			'downPayment' => NULL, 'amountDueForPayment' => NULL, 'installments' => [], 'paymentMethod' => NULL,
			// Écrites telles quelles, comme celles d'un Factur-X : ce que `secure()` retient n'est pas l'objet du cas
			'structured' => TRUE,
		];

		$this->withReader(['read' => fn() => ['text' => 'Ticket du décor', 'values' => $values]], function() use($eProof) {

			\queue\QueueLib::serve(new \queue\Task([
				'reference' => $this->eStructure['id'],
				'action' => ReadLib::TREAT,
				'element' => $eProof['id'],
				'tries' => 0,
			]));

		});

		$eProof = $this->reload($eProof);

		$this->assertEquals([Proof::READ, $amount], [$eProof['reading'], $eProof['amount']], 'contrôle du décor : le justificatif est lu');
		$this->assertEquals([$hash], array_values(SuggestionLib::getByProof($eProof)->getColumn('hash')), 'l\'écriture de l\'exercice créé depuis lui est proposée');

	}

	private function withoutReader(\Closure $run): void {

		$this->withReader([], $run);

	}

	/** Joue `$run` sous la lecture `$reader`, puis remet celle de l'installation. */
	private function withReader(array $reader, \Closure $run): void {

		$property = new \ReflectionProperty(ReaderLib::class, 'reader');
		$saved = $property->getValue();
		$property->setValue(NULL, $reader);

		try {
			$run();
		} finally {
			$property->setValue(NULL, $saved);
		}

	}

	/**
	 * Un dépôt annulé pendant sa lecture emporte le justificatif sans corbeille : à la fin de la lecture, il n'y a plus
	 * de ligne à relire sous verrou. La tâche se termine sans avertissement ni report, et n'écrit rien, à la première
	 * lecture comme à la relance de l'administration.
	 */
	public function testAProofDeletedDuringItsReading(): void {

		$this->connectAs(\structure\Role::FULL);

		foreach([FALSE, TRUE] as $again) {

			$case = $again ? 'relance' : 'première lecture';

			$eProof = $this->depositOk();

			if($again) {

				$this->treat($eProof, fn() => $this->getFacturx());

				$this->assertEquals('FX-7', $this->reload($eProof)['number'], 'témoin : laissé en place, le même justificatif est lu');

				ReadLib::pushAgain(\structure\StructureLib::getById($this->eStructure['id']), $eProof);

			}

			$cFile = FileLib::getByProof($eProof);
			$eTask = $this->getTask($eProof);
			$filesBefore = StoredFileTest::getLeft();

			// Retirée comme le lanceur de la file la retire une fois servie : une tâche trouvée ensuite est une lecture remise
			\queue\Task::model()->delete($eTask);

			$this->assertEquals(Proof::READING, $this->reload($eProof)['reading'], $case.', contrôle du décor : le justificatif attend sa lecture');

			$isDeleted = FALSE;
			$isPostponed = FALSE;
			$warnings = [];

			set_error_handler(function(int $errno, string $message) use (&$warnings) {
				$warnings[] = $message;
				return TRUE;
			});

			try {

				ReadLib::treatByTask($eTask, facturx: function() use ($eProof, &$isDeleted) {

					ProofLib::delete($this->reload($eProof), cancel: TRUE);
					$isDeleted = $this->reload($eProof)->empty();

					return $this->getFacturx();

				}, company: fn() => NULL);

			} catch(\queue\TaskPostponed) {
				$isPostponed = TRUE;
			} finally {
				restore_error_handler();
			}

			$this->assertTrue($isDeleted, $case.', contrôle du décor : le justificatif est supprimé sans corbeille pendant la lecture');
			$this->assertEquals([], $warnings, $case.' : la lecture finit sans avertissement');
			$this->assertFalse($isPostponed, $case.' : la lecture n\'est pas reportée');
			$this->assertTrue($this->reload($eProof)->empty(), $case.' : le justificatif ne revient pas');
			$this->assertEquals([], FileLib::getByProof($eProof)->getIds(), $case.' : ni ses pages');
			$this->assertTrue($this->getTask($eProof)->empty(), $case.' : aucune lecture n\'est remise en file');
			$this->assertEquals([\media\Media::DELETED], array_values($this->getMediaStatuses($cFile)), $case.' : son fichier est à retirer du disque');
			$this->assertEquals($filesBefore, StoredFileTest::getLeft(), $case.' : la lecture n\'a laissé aucun fichier dans le stockage');
			$this->assertTrue(Proof::model()->inTransaction(), $case.' : la transaction de l\'appelant reste ouverte');

		}

	}

	private function treat(Proof $eProof, \Closure $facturx): void {

		ReadLib::treatByTask(new \queue\Task([
			'reference' => $this->eStructure['id'],
			'element' => $eProof['id'],
			'tries' => 0,
		]), facturx: $facturx, company: fn() => NULL);

	}

	private function getTask(Proof $eProof): \queue\Task {

		return \queue\Task::model()
			->select(\queue\Task::getSelection())
			->whereReference($this->eStructure['id'])
			->whereAction(ReadLib::TREAT)
			->whereElement($eProof['id'])
			->get();

	}

	private function getFacturx(): string {

		return '<?xml version="1.0" encoding="UTF-8"?>
<rsm:CrossIndustryInvoice xmlns:rsm="'.\invoicing\CiiReadLib::RSM.'" xmlns:ram="'.\invoicing\CiiReadLib::RAM.'" xmlns:udt="'.\invoicing\CiiReadLib::UDT.'">
	<rsm:ExchangedDocument><ram:ID>FX-7</ram:ID><ram:TypeCode>380</ram:TypeCode></rsm:ExchangedDocument>
	<rsm:SupplyChainTradeTransaction>
		<ram:ApplicableHeaderTradeAgreement><ram:SellerTradeParty><ram:Name>Coopérative du Lauragais</ram:Name></ram:SellerTradeParty></ram:ApplicableHeaderTradeAgreement>
		<ram:ApplicableHeaderTradeSettlement><ram:SpecifiedTradeSettlementHeaderMonetarySummation><ram:GrandTotalAmount>42.00</ram:GrandTotalAmount></ram:SpecifiedTradeSettlementHeaderMonetarySummation></ram:ApplicableHeaderTradeSettlement>
	</rsm:SupplyChainTradeTransaction>
</rsm:CrossIndustryInvoice>';

	}

}
?>
