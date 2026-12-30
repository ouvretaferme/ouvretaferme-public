<?php
namespace proof;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La recherche des deux écrans qui rapprochent à la main : la fiche d'un justificatif, qui cherche une opération, et le
 * panneau d'une ligne, qui cherche un justificatif. La liste est celle de la dernière recherche quel que soit l'ordre des
 * réponses, ce qu'on coche ou décoche en l'attendant reste, et la recherche d'une fiche quittée ne remplit pas celle qu'on a
 * ouverte. Au retour sur la fiche, les lignes laissées cochées se recochent, même si l'on tape avant la réponse.
 *
 * Sans base : les éléments sont construits à la main, sans indice de confiance. Ce que la recherche trouve est éprouvé par
 * Candidate.
 *
 * Lancement : dev/test package=proof file=AttachSearchLatest
 */
class AttachSearchLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function setUp(): void {

		parent::setUp();

		// Un identifiant qu'aucune structure ne porte, que les adresses des écrans recopient
		\structure\Structure::setConnected(new \structure\Structure(['id' => PHP_INT_MAX, 'eFinancialYear' => new \financialYear\FinancialYear()]));

	}

	public function tearDown(): void {

		\structure\Structure::resetConnected();

		parent::tearDown();

	}

	public function testRowsAreTheOnesOfTheLastSearch(): void {

		$this->assertEquals([['3']], $this->playSheet('
			await search("cash", "graines");
			await search("cash", "plants");
			await answer(1, answers.cashPlants);
			await answer(0, answers.cashSeeds);
			return [getRows("cash")];
		'), 'les lignes de la première recherche, arrivées après, ne remplacent pas celles de la seconde');

	}

	public function testRowsAreAskedOnceTheSearchIsTyped(): void {

		$this->assertEquals(['plants'], $this->playSheet('
			const input = get(`[data-tab="cash"] [type="search"]`);
			type(input, "pl");
			await wait(100);
			type(input, "plan");
			await wait(100);
			type(input, "plants");
			await wait(300);
			return requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("search"));
		'), 'un mot tapé d\'une traite ne demande que la recherche du mot entier');

	}

	public function testRowsDoNotReachTheSheetOfAnotherProof(): void {

		$this->assertEquals([['9'], '2'], $this->playSheet('
			await search("cash", "graines");
			open(screens.other);
			await answer(0, answers.cashSeeds);
			return [getRows("cash"), get(`[data-tab="cash"] a.btn`).getAttribute("post-id")];
		'), 'les lignes cherchées depuis un justificatif ne remplacent pas celles d\'un autre, et ses boutons rattachent le sien');

	}

	public function testRowCheckedWhileSearchingStays(): void {

		$this->assertEquals([['1', '2'], [['cash[]', '1']]], $this->playSheet('
			await search("cash", "graines");
			click(getBox("cash", 1));
			await answer(0, answers.cashSeedsKept);
			return [getRows("cash"), getSelection()];
		'), 'une ligne cochée en attendant la réponse reste cochée, une seule fois, en tête de ce que la recherche a trouvé');

	}

	public function testCardCheckedWhileSearchingStays(): void {

		$this->assertEquals([['1', '2'], [['cashflow[]', '1']]], $this->playSheet('
			await search("cashflow", "graines");
			click(getBox("cashflow", 1));
			await answer(0, answers.cashflowSeedsKept);
			return [getRows("cashflow"), getSelection()];
		'), 'une opération bancaire cochée en attendant la réponse reste cochée, une seule fois, en tête de ce que la recherche a trouvé');

	}

	public function testCardCheckedWhileSearchingStaysWithoutResult(): void {

		$this->assertEquals([['1'], [['cashflow[]', '1']]], $this->playSheet('
			await search("cashflow", "introuvable");
			click(getBox("cashflow", 1));
			await answer(0, answers.cashflowNone);
			return [getRows("cashflow"), getSelection()];
		'), 'une opération bancaire cochée en attendant la réponse reste, même quand la recherche ne trouve rien');

	}

	public function testRowsLeftCheckedComeBackEvenWhenTyping(): void {

		$this->assertEquals([['1'], ['3', '1'], [['cash[]', '1']]], $this->playSheet('
			await search("cash", "plants");
			await answer(1, answers.cashPlantsKept);
			await answer(0, answers.cashSeedsKept);
			return [new URL(requests[1].url, "https://www.dev").searchParams.getAll("kept[]"), getRows("cash"), getSelection()];
		', ['proofSearch' => ['cash' => 'graines'], 'proofCash' => [1]]), 'la recherche tapée pendant la relecture redemande la ligne laissée cochée, et la recoche');

	}

	public function testEachTabGetsBackItsRowsLeftChecked(): void {

		$this->assertEquals([[['cashflow[]', '1'], ['cash[]', '1'], ['hash[]', 'aaa']]], $this->playSheet('
			await answer(2, answers.operationKept);
			await answer(1, answers.cashSeedsKept);
			await answer(0, answers.cashflowSeedsKept);
			return [getSelection()];
		', ['proofCashflow' => [1], 'proofCash' => [1], 'proofHash' => ['aaa']]), 'les trois onglets se relisent ensemble : la réponse de l\'un ne fait pas perdre celle des autres');

	}

	public function testProofsCheckedAndDetachedWhileSearchingStaySo(): void {

		$this->assertEquals([['1', '2', '3'], ['2']], $this->playPanel('
			await search("plants");
			click(getBox(1));
			click(getBox(2));
			await answer(0, answers.plants);
			return [getRows(), getChecked()];
		'), 'en attendant la réponse, on décoche un justificatif rattaché et on en coche un autre : les deux restent tels quels');

	}

	/**
	 * `$scenario` joué sur la fiche du justificatif 1, dont chaque onglet propose une ligne, `$state` étant ce qu'on y avait
	 * laissé. `screens.other` est la fiche du justificatif 2, qui propose la ligne de caisse 9.
	 */
	private function playSheet(string $scenario, array $state = []): ?array {

		$getProof = fn(int $id, array $state = []) => new Proof([
			'id' => $id,
			'direction' => Proof::IN,
			'ratable' => FALSE,
			'targets' => ['cashflow', 'cash', 'operation'],
			'candidatesHidden' => ['cashflow' => FALSE, 'cash' => FALSE, 'operation' => FALSE],
			'attachState' => $state + ['proofTab' => 'cash', 'proofSearch' => [], 'proofCashflow' => [], 'proofCash' => [], 'proofHash' => []]
		]);

		$getAnswer = fn(string $target, \Collection $cTarget) => $this->getScreenAnswer('proof/proof', 'candidates', [
			'e' => $getProof(1),
			'target' => $target,
			'cCandidate' => $cTarget,
			'searching' => TRUE,
			'expanded' => FALSE,
			'hidden' => FALSE
		]);

		$ui = new ProofUi();

		return $this->play(
			[
				'sheet' => $ui->getAttachForm($getProof(1, $state), $this->getCashflows(1), $this->getCashes(1), $this->getOperations('aaa')),
				'other' => $ui->getAttachForm($getProof(2), $this->getCashflows(1), $this->getCashes(9), $this->getOperations('aaa'))
			],
			[
				'cashSeeds' => $getAnswer('cash', $this->getCashes(2)),
				'cashSeedsKept' => $getAnswer('cash', $this->getCashes(2, 1)),
				'cashPlants' => $getAnswer('cash', $this->getCashes(3)),
				'cashPlantsKept' => $getAnswer('cash', $this->getCashes(3, 1)),
				'cashflowSeedsKept' => $getAnswer('cashflow', $this->getCashflows(2, 1)),
				'cashflowNone' => $getAnswer('cashflow', new \Collection()),
				'operationKept' => $getAnswer('operation', $this->getOperations('bbb', 'aaa'))
			],
			'
				open(screens.sheet);
				const getBoxes = tab => [...document.querySelectorAll(`[data-tab="${tab}"] [name="batch[]"]`)];
				const getBox = (tab, value) => getBoxes(tab).find(box => box.value === String(value));
				const getRows = tab => getBoxes(tab).map(box => box.value);
				const getSelection = () => get("#batch-proof-attach").classList.contains("hide") ? [] : JSON.parse(get(`#batch-proof-attach [data-batch-contains="post"]`).getAttribute("data-ajax-body"));
				const search = (tab, text) => {
					type(get(`[data-tab="${tab}"] [type="search"]`), text);
					return wait(300);
				};
				'.$scenario
		);

	}

	/** Le même jeu sur le panneau d'une immobilisation, rattachée au justificatif 1 et où une recherche a trouvé le 2. */
	private function playPanel(string $scenario): ?array {

		// Le droit de détacher dépend du membre et de l'offre, éprouvés ailleurs
		$eAssetLinked = new class(['proof' => $this->getProof(1)]) extends Asset {

			public function assertDelete(): bool {
				return TRUE;
			}

		};

		$cAssetLinked = new \Collection([$eAssetLinked]);

		$panel = new ProofUi()->attach(
			new Asset(['asset' => new \asset\Asset(['id' => 1, 'description' => 'Tracteur', 'accountLabel' => '2182', 'value' => 1000.0])]),
			$cAssetLinked, $cAssetLinked, new \Collection(), new \Collection(), cProof: new \Collection([$this->getProof(2)])
		);

		return $this->play(
			['panel' => $panel->body.$panel->footer],
			[
				'plants' => $this->getScreenAnswer('proof/proof', 'searchAsset', [
					'cProof' => new \Collection([$this->getProof(3)]),
					'none' => FALSE,
					'expanded' => FALSE,
					'hidden' => FALSE,
					'searching' => TRUE
				])
			],
			'
				open(screens.panel);
				const getBoxes = () => [...document.querySelectorAll(`[name="proof[]"]`)];
				const getBox = value => getBoxes().find(box => box.value === String(value));
				const getRows = () => getBoxes().map(box => box.value);
				const getChecked = () => getBoxes().filter(box => box.checked).map(box => box.value);
				const search = text => {
					type(get(`[type="search"]`), text);
					return wait(300);
				};
				'.$scenario
		);

	}

	private function play(array $screens, array $answers, string $scenario): ?array {
		return $this->playScreen(['framework/util/static/js/batch.js', 'accounting/proof/static/js/proof.js'], $screens, $answers, $scenario);
	}

	private function getCashflows(int ...$ids): \Collection {

		return new \Collection(array_map(fn(int $id) => new \bank\Cashflow([
			'id' => $id,
			'date' => '2026-10-02',
			'memoNature' => NULL,
			'memoTitle' => 'Opération '.$id,
			'memoMotif' => '',
			'memoReferences' => [],
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -10.0 * $id,
			'status' => \bank\Cashflow::WAITING,
			'cReconciliation' => new \Collection(),
			'cOperationCashflow' => new \Collection(),
			'proofStatus' => NULL,
			'uncovered' => NULL,
			'eSuggestion' => new Suggestion()
		]), $ids));

	}

	private function getCashes(int ...$ids): \Collection {

		return new \Collection(array_map(fn(int $id) => new \cash\Cash([
			'id' => $id,
			'date' => '2026-10-02',
			'position' => NULL,
			'register' => new \cash\Register(['id' => 1, 'color' => '#505075']),
			'description' => 'Achat '.$id,
			'type' => \cash\Cash::DEBIT,
			'amountIncludingVat' => 10.0 * $id,
			'proofStatus' => NULL,
			'cProofCash' => new \Collection(),
			'uncovered' => NULL,
			'opposite' => FALSE,
			'eSuggestion' => new Suggestion()
		]), $ids));

	}

	private function getOperations(string ...$hashes): \Collection {

		return new \Collection(array_map(fn(string $hash) => new \journal\Operation([
			'hash' => $hash,
			'date' => '2026-10-02',
			'description' => 'Écriture '.$hash,
			'amount' => 10.0,
			'financialYearId' => 1,
			'cProofOperation' => new \Collection(),
			'eSuggestion' => new Suggestion()
		]), $hashes));

	}

	private function getProof(int $id): Proof {

		return new Proof([
			'id' => $id,
			'name' => 'Facture '.$id,
			'fileName' => 'facture-'.$id.'.pdf',
			'type' => Proof::PDF,
			'files' => 1,
			'size' => 1000,
			'erasedAt' => NULL,
			'date' => '2026-10-02',
			'nature' => Proof::INVOICE,
			'amount' => 10.0,
			'currency' => NULL,
			'thirdParty' => new \thirdParty\ThirdParty(),
			'thirdPartyName' => NULL,
			'doubted' => new \Set(0),
			'edited' => new \Set(0),
			'excerpt' => NULL,
			'opposite' => FALSE,
			'linked' => 0,
			'cProofCashflow' => new \Collection(),
			'cProofCash' => new \Collection(),
			'cProofOperation' => new \Collection(),
			'cProofAsset' => new \Collection()
		]);

	}

}
?>
