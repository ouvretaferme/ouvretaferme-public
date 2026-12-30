<?php
namespace proof;

/**
 * Un justificatif supprimé sans corbeille pendant qu'on l'écrit (`ProofLib::update()`), que la page ou la tâche de fond a
 * lu juste avant. La correction depuis la fiche ou la liste, le nom et la sortie de corbeille disent que le justificatif
 * est supprimé, et ne laissent rien au journal ni sur le tiers. Une écriture en tâche de fond s'arrête sans erreur, sans refus et
 * sans rien pousser dans la file. Mis à la corbeille au même moment, il se corrige comme avant.
 *
 * La suppression est jouée à deux moments : avant la transaction de l'écriture, puis entre ses lectures et son `UPDATE`.
 * Une seule connexion joue les deux gestes : l'attente du verrou d'une suppression en cours ne se voit pas ici.
 *
 * Lancement : dev/test package=proof file=UpdateDeleted
 */
class UpdateDeletedTest extends ProofFixtureTest {

	/** La méthode du modèle qui déclenche la suppression : l'ouverture de la transaction, ou l'écriture de la ligne. */
	const MOMENTS = ['beginTransaction', 'update'];

	public function setUp(): void {

		parent::setUp();

		$this->connectAuthor();

	}

	/** Chaque jeu de colonnes prend un autre chemin d'`update()` : l'écriture seule, les propositions, le doublon et la facture. */
	public function testTheBackgroundStopsSilently(): void {

		foreach([
			'name' => 'Renommé',
			'siren' => $this->getSiren(),
			'reading' => Proof::UNREADABLE,
			'folder' => Proof::INSURANCE,
			'currency' => 'EUR',
			'amount' => 48.0,
			'number' => 'F-2026-9',
			'nature' => Proof::INVOICE,
		] as $property => $value) {

			foreach(self::MOMENTS as $moment) {

				// Le nom s'écrit sans transaction : seul son `UPDATE` peut déclencher la suppression
				if($moment === 'beginTransaction' and $property === 'name') {
					continue;
				}

				$case = $property.', '.$moment;

				$eProof = $this->reload($this->depositOk());
				$eProof[$property] = $value;

				$this->assertSilent($moment, $eProof, [$property], $case);

			}

		}

	}

	/** Un élément qui ne porte que son identifiant et la valeur à écrire, sans le doublon ni la facture que l'écriture calcule. */
	public function testAPartialElementStopsSilently(): void {

		foreach(self::MOMENTS as $moment) {
			$this->assertSilent($moment, new Proof(['id' => $this->depositOk()['id'], 'amount' => 48.0]), ['amount'], 'élément partiel, '.$moment);
		}

	}

	/** Le lien à une facture électronique, que quatre chemins écrivent, relit la nature sous verrou. */
	public function testTheInvoicingLinkStopsSilently(): void {

		foreach(self::MOMENTS as $moment) {

			$hash = $this->createOperationGroup(48.0, 'Facture du justificatif supprimé');

			$eProof = $this->reload($this->depositOk());
			$eProof['invoicing'] = $this->createInvoicingReceived($hash, 48.0);

			$this->assertSilent($moment, $eProof, ['invoicing'], 'invoicing, '.$moment);

		}

	}

	/** Un relevé bancaire supprimé n'est pas envoyé à la banque ; laissé en place, il l'est. */
	public function testADeletedStatementIsNotPushed(): void {

		\queue\QueueLib::setDiscard(FALSE);

		$elements = [];

		try {

			$eProof = $this->reload($this->depositOk(name: 'releve.pdf'));
			$elements[] = $eProof['id'];

			$eProof['nature'] = Proof::BANK_STATEMENT;
			ProofLib::update($eProof, ['nature']);

			$this->assertEquals(1, $this->countStatementTasks($eProof), 'témoin : laissé en place, le relevé part dans la file');

			foreach(self::MOMENTS as $moment) {

				$eProof = $this->reload($this->depositOk(name: 'releve.pdf'));
				$elements[] = $eProof['id'];

				$eProof['nature'] = Proof::BANK_STATEMENT;

				$this->assertSilent($moment, $eProof, ['nature'], 'relevé, '.$moment);
				$this->assertEquals(0, $this->countStatementTasks($eProof), $moment.' : aucun envoi n\'attend');

			}

		} finally {

			// La file vit dans la base commune : ce que le cas y a poussé s'efface à la main
			\queue\Task::model()
				->whereReference($this->eStructure['id'])
				->whereAction('IN', [BankStatementLib::TREAT, ReadLib::TREAT])
				->whereElement('IN', $elements)
				->delete();

		}

	}

	/** « Corriger le justificatif », les saisies rapides et le nom : le refus se dit, et le journal ne garde pas une correction jamais écrite. */
	public function testThePagesSayItIsDeleted(): void {

		$eThirdParty = $this->createThirdPartyByName('Fournisseur du justificatif supprimé '.uniqid());

		foreach([
			'corriger' => ['doComplete', ['number' => 'F-2026-9', 'amount' => '48.00', 'currency' => 'EUR']],
			'numéro' => ['/@module/proof/Proof/doQuick', ['property' => 'number', 'number' => 'F-2026-9']],
			'SIREN' => ['/@module/proof/Proof/doQuick', ['property' => 'siren', 'siren' => $this->getSiren()]],
			'tiers' => ['/@module/proof/Proof/doQuick', ['property' => 'thirdParty', 'thirdParty' => (string)$eThirdParty['id']]],
			'dossier de la fiche' => ['/@module/proof/Proof/doQuick', ['property' => 'folder', 'folder' => Proof::INSURANCE]],
			'dossier de la liste' => ['/@module/proof/Proof/doQuick', ['property' => 'folder', 'folder' => Proof::INSURANCE, 'origin' => 'list']],
			'nom' => ['doUpdateName', ['name' => 'Renommé']],
		] as $case => [$action, $input]) {

			foreach(self::MOMENTS as $moment) {

				// Le nom s'écrit sans transaction : seul son `UPDATE` peut déclencher la suppression
				if($case === 'nom' and $moment === 'beginTransaction') {
					continue;
				}

				$eProof = $this->depositOk();
				$eProof['siren'] = $this->getSiren();
				ProofLib::update($eProof, ['siren']);

				$thrown = $this->deleteDuring($moment, $eProof, fn() => $this->runPage($action, 'POST', ['id' => (string)$eProof['id']] + $input, 'proof/proof'), $case.', '.$moment);

				$this->assertEquals(['File::proof.deleted'], $this->getFails($thrown), $case.', '.$moment.' : le refus dit que le justificatif est supprimé');
				$this->assertEquals(0, $this->countLogs($eProof, \securing\LogSetting::EVENT_PROOF_CORRECT), $case.', '.$moment.' : aucune correction au journal');

			}

		}

		$this->assertEquals(NULL, \thirdParty\ThirdPartyLib::getById($eThirdParty['id'], ['id', 'siren'])['siren'], 'le tiers ne reçoit pas le SIREN d\'un justificatif supprimé');

	}

	/** Un tiers créé depuis la fiche, puis une trame qui autoliquide l'achat : les deux corrigent le justificatif et l'écrivent au journal. */
	public function testTheOtherScreensSayItIsDeleted(): void {

		$eFinancialYear = $this->getFinancialYear();

		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
		]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$ePattern = $this->createPatternAutoLiquidation();

		foreach([
			'tiers créé' => fn(Proof $eProof) => $this->runPage('doCreate', 'POST', ['origin' => 'proof', 'proof' => (string)$eProof['id'], 'name' => 'Fournisseur neuf '.uniqid()], 'thirdParty/index'),
			'trame' => fn(Proof $eProof) => $this->runPage('selectPattern', 'POST', ['proof' => (string)$eProof['id'], 'pattern' => (string)$ePattern['id'], 'patternNext' => '1'], 'journal/operation'),
		] as $case => $run) {

			$eProof = $this->depositPurchase($eFinancialYear);

			$this->assertEquals([], $this->getFails($run($eProof)), $case.', témoin : accepté en place');
			$this->assertEquals(1, $this->countLogs($eProof, \securing\LogSetting::EVENT_PROOF_CORRECT), $case.', témoin : la correction est au journal');

			foreach(self::MOMENTS as $moment) {

				$eProof = $this->depositPurchase($eFinancialYear);

				$thrown = $this->deleteDuring($moment, $eProof, fn() => $run($eProof), $case.', '.$moment);

				$this->assertEquals(['File::proof.deleted'], $this->getFails($thrown), $case.', '.$moment.' : le refus dit que le justificatif est supprimé');
				$this->assertEquals(0, $this->countLogs($eProof, \securing\LogSetting::EVENT_PROOF_CORRECT), $case.', '.$moment.' : aucune correction au journal');

			}

		}

	}

	/** Le rangement de plusieurs justificatifs ne compte que ceux qui restent : aucun refus, et les autres sont rangés. */
	public function testABatchCountsOnlyWhatIsFiled(): void {

		$this->assertEquals(2, count($this->fileBatch([$this->depositOk(name: 'facture-a.pdf'), $this->depositOk(name: 'facture-b.pdf')])), 'témoin : deux justificatifs en place sont rangés');

		foreach(self::MOMENTS as $moment) {

			foreach([
				'le premier de deux' => [$this->depositOk(name: 'facture-a.pdf'), $this->depositOk(name: 'facture-b.pdf')],
				'le seul coché' => [$this->depositOk(name: 'facture-c.pdf')],
			] as $case => $proofs) {

				$updated = NULL;
				$fw = new \FailWatch();

				$thrown = $this->deleteDuring($moment, $proofs[0], function() use($proofs, &$updated): ?\Throwable {
					$updated = $this->fileBatch($proofs);
					return NULL;
				}, $case.', '.$moment);

				$this->assertEquals([NULL, []], [$thrown, $fw->get()], $case.', '.$moment.' : ni erreur ni refus');
				$this->assertEquals(array_map(fn(Proof $e) => $e['id'], array_slice($proofs, 1)), $updated, $case.', '.$moment.' : le justificatif supprimé n\'est pas compté');

				foreach(array_slice($proofs, 1) as $eProof) {
					$this->assertEquals(Proof::INSURANCE, $this->reload($eProof)['folder'], $case.', '.$moment.' : l\'autre est rangé');
				}

			}

		}

	}

	/** Les mêmes envois sur un justificatif en place, puis sur un justificatif mis à la corbeille au même moment, se passent comme avant. */
	public function testAProofInPlaceOrTrashedIsCorrected(): void {

		foreach(['en place' => FALSE, 'à la corbeille' => TRUE] as $case => $isTrashed) {

			foreach([
				'corriger' => ['doComplete', ['number' => 'F-2026-9']],
				'numéro' => ['/@module/proof/Proof/doQuick', ['property' => 'number', 'number' => 'F-2026-9']],
			] as $gesture => [$action, $input]) {

				$eProof = $this->depositOk();
				$run = fn() => $this->runPage($action, 'POST', ['id' => (string)$eProof['id']] + $input, 'proof/proof');

				$thrown = $isTrashed ?
					$this->playDuring('update', fn() => ProofLib::delete($this->reload($eProof)), $run, $case.', '.$gesture) :
					$run();

				$this->assertEquals([], $this->getFails($thrown), $case.', '.$gesture.' : accepté');

				$eProofNew = $this->reload($eProof);

				$this->assertEquals([$isTrashed ? Proof::DELETED : Proof::ACTIVE, 'F-2026-9'], [$eProofNew['status'], $eProofNew['number']], $case.', '.$gesture.' : le numéro s\'enregistre et l\'état reste');
				$this->assertEquals(1, $this->countLogs($eProof, \securing\LogSetting::EVENT_PROOF_CORRECT), $case.', '.$gesture.' : la correction est au journal');

			}

		}

	}

	/** Une valeur déjà en base ne change aucune ligne : ce n'est pas un justificatif supprimé, la suite se joue. */
	public function testAnUnchangedValueIsNotADeletedProof(): void {

		$eProof = $this->reload($this->depositOk());
		$eProof['amount'] = 48.0;
		$eProof['currency'] = 'EUR';
		$eProof['date'] = $this->getFinancialYear()['startDate'];
		$eProof['nature'] = Proof::INVOICE;
		$eProof['direction'] = Proof::IN;
		$eProof['reading'] = Proof::READ;

		$properties = ['amount', 'currency', 'date', 'nature', 'direction', 'reading'];
		ProofLib::update($eProof, $properties);

		// Hors de `CashflowLib`, qui relancerait les propositions : le cas attend celle que fait `update()`
		$this->createBankCashflow(\bank\Cashflow::DEBIT, -48.0, 'Achat du décor', $eProof['date']);

		SuggestionLib::deleteProposedByProof($eProof);

		$this->assertEquals(0, $this->countSuggestions($eProof), 'contrôle du décor : rien n\'est proposé');

		ProofLib::update($eProof, $properties);

		$this->assertEquals(1, $this->countSuggestions($eProof), 'les mêmes valeurs réécrites relancent les propositions');

	}

	/** Vidé de la corbeille pendant qu'on l'en sort : le refus se dit, ni sortie au journal ni lecture relancée. */
	public function testARestoreSaysItIsDeleted(): void {

		$eProof = $this->depositOk();

		ProofLib::delete($this->reload($eProof));

		$this->assertEquals(Proof::DELETED, $this->reload($eProof)['status'], 'contrôle du décor : à la corbeille');

		$thrown = $this->playDuring(
			'beginTransaction',
			fn() => ProofLib::purge($this->reload($eProof), \securing\LogSetting::EVENT_PROOF_PURGE),
			fn() => $this->runPage('doRestore', 'POST', ['id' => (string)$eProof['id']], 'proof/proof'),
			'sortie de corbeille'
		);

		$this->assertTrue($this->reload($eProof)->empty(), 'le justificatif ne revient pas');
		$this->assertEquals(['File::proof.deleted'], $this->getFails($thrown), 'le refus dit que le justificatif est supprimé');
		$this->assertEquals(0, $this->countLogs($eProof, \securing\LogSetting::EVENT_PROOF_UNTRASH), 'aucune sortie de corbeille au journal');

	}

	private function assertSilent(string $moment, Proof $eProof, array $properties, string $case): void {

		$fw = new \FailWatch();
		$warnings = [];

		set_error_handler(function(int $errno, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$thrown = $this->deleteDuring($moment, $eProof, fn() => ProofLib::update($eProof, $properties), $case);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([NULL, [], []], [($thrown === NULL) ? NULL : get_class($thrown).' '.$thrown->getMessage(), $warnings, $fw->get()], $case.' : ni erreur, ni avertissement, ni refus');
		$this->assertEquals(0, $this->countSuggestions($eProof), $case.' : aucune proposition');
		$this->assertTrue(Proof::model()->inTransaction(), $case.' : la transaction de l\'appelant reste ouverte');

	}

	/** `$play` joué pendant que le justificatif est supprimé sans corbeille, comme un dépôt annulé. */
	private function deleteDuring(string $moment, Proof $eProof, \Closure $play, string $case): ?\Throwable {

		$thrown = $this->playDuring($moment, fn() => ProofLib::delete(ProofLib::getById($eProof['id']), cancel: TRUE), $play, $case);

		$this->assertTrue(ProofLib::getById($eProof['id'])->empty(), $case.', contrôle du décor : le justificatif est supprimé, et ne revient pas');

		return $thrown;

	}

	/**
	 * `$play` joué avec `$during` glissé à la première `$moment` du modèle des justificatifs, juste avant elle : ce que fait
	 * une autre personne entre la lecture et l'écriture. Rend ce que `$play` lève ou rend, `NULL` pour rien.
	 */
	private function playDuring(string $moment, \Closure $during, \Closure $play, string $case): ?\Throwable {

		$property = new \ReflectionProperty(ProofElement::class, 'model');
		$mProof = Proof::model();
		$isPlayed = FALSE;

		$mProofDuring = new class extends ProofModel {

			public string $moment;
			public \Closure $during;

			public function beginTransaction(): bool {

				if($this->moment === 'beginTransaction') {
					($this->during)();
				}

				return parent::beginTransaction();

			}

			public function update($data, ?array $properties = NULL): int {

				if($this->moment === 'update') {
					($this->during)();
				}

				return parent::update($data, $properties);

			}

		};

		$mProofDuring->moment = $moment;
		$mProofDuring->during = function() use($property, $mProof, $during, &$isPlayed): void {

			if($isPlayed) {
				return;
			}

			$isPlayed = TRUE;

			$property->setValue(NULL, $mProof);
			$during();

		};

		$property->setValue(NULL, $mProofDuring);

		try {
			$thrown = $play();
		} catch(\Throwable $exception) {
			$thrown = $exception;
		} finally {
			$property->setValue(NULL, $mProof);
			$mProof->reset();
		}

		$this->assertTrue($isPlayed, $case.', contrôle du décor : l\'autre geste passe pendant l\'écriture');

		return $thrown;

	}

	/** @return int[] */
	private function fileBatch(array $proofs): array {
		return ProofLib::updateFolderBatch(ProofLib::getByIds(array_map(fn(Proof $e) => $e['id'], $proofs)), ['folder' => Proof::INSURANCE]);
	}

	/** Un achat lu à 0 %, sans mention d'autoliquidation. */
	private function depositPurchase(\financialYear\FinancialYear $eFinancialYear): Proof {

		$eProof = $this->depositOk();
		$eProof['reading'] = Proof::READ;
		$eProof['date'] = $eFinancialYear['startDate'];
		$eProof['amount'] = 100.0;
		$eProof['vatByRate'] = [['rate' => 0, 'base' => 100.0, 'amount' => 0.0]];
		$eProof['currency'] = 'EUR';

		ProofLib::update($eProof, ['reading', 'date', 'amount', 'vatByRate', 'currency']);

		return $eProof;

	}

	private function createPatternAutoLiquidation(): \journal\Pattern {

		$fw = new \FailWatch();

		$ePattern = new \journal\Pattern();
		$ePattern->build(\journal\PatternLib::getPropertiesCreate('fromOperations'), [
			'name' => 'Achat autoliquidé '.uniqid(),
			'privateShare' => NULL,
			'privateAccountNumber' => NULL,
			'privateAccountLabel' => NULL,
			'accountNumber' => ['606'],
			'accountLabel' => [\account\AccountLabelLib::pad('606')],
			'description' => [NULL],
			'type' => [\journal\Operation::DEBIT],
			'amountMode' => [\journal\PatternLine::FULL],
			'amountValue' => [NULL],
			'amountFixed' => [NULL],
			'vatRate' => ['20'],
			'vatCoefficient' => ['100'],
			'vatRule' => [\journal\PatternLine::VAT_AUTO_LIQUIDATION],
			'lineId' => [''],
		]);

		$this->assertEquals([], array_column($fw->get(), 1), 'contrôle du décor : la trame est acceptée');

		\journal\PatternLib::create($ePattern);

		return \journal\PatternLib::getById($ePattern['id']);

	}

	private function countStatementTasks(Proof $eProof): int {
		return \queue\TaskLib::getByElements($this->eStructure['id'], BankStatementLib::TREAT, [$eProof['id']])->count();
	}

	private function countSuggestions(Proof $eProof): int {
		return Suggestion::model()->whereProof($eProof)->count();
	}

	private function countLogs(Proof $eProof, string $event): int {

		return \securing\Log::model()
			->whereProof($eProof)
			->whereEvent($event)
			->count();

	}

	/** Les refus que la page rend, le nom de ce qu'elle lève d'autre qu'une réponse, aucun quand elle répond. */
	private function getFails(?\Throwable $thrown): array {

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		if($thrown instanceof \ReloadAction or $thrown instanceof \ReloadLayerAction or $thrown instanceof \ViewAction) {
			return [];
		}

		return [($thrown === NULL) ? 'rien' : get_class($thrown).' '.$thrown->getMessage()];

	}

}
?>
