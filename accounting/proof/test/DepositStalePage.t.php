<?php
namespace proof;

/**
 * Les pages d'un dépôt ajoutées ou retirées depuis un panneau resté ouvert (« Mes justificatifs », `mine.p.php`,
 * routes `doCreateFile` et `doDeleteFile`), alors que la comptabilité a traité le justificatif entre-temps : la
 * personne lit l'alerte qui dit pourquoi, jamais `NotExpectedAction`, et rien n'est écrit.
 *
 * Chaque état refusé est joué par la route, sur un justificatif d'une page puis de deux, après le même ajout
 * accepté tant que la cause n'est pas posée. L'ajout accepté s'arrête à « Fichier non reçu » : un fichier de `$_FILES` ne se joue pas
 * hors d'un vrai envoi (`is_uploaded_file()`), et ce refus-là vient après toutes les gardes du justificatif.
 *
 * Une page déjà retirée, ou partie avec son dépôt, se dit à qui l'a déposée, avec ce qui reste ; toute autre page
 * absente reste introuvable.
 *
 * Ce que `FileLib` refuse sous son verrou est dans `DepositMine.t.php` : la dernière page d'un justificatif cité, et
 * l'état changé après la garde de la route. Ici la route refuse avant toute transaction, et une route qui
 * annule ce qu'elle a écrit arrête la méthode (`runPage()`).
 *
 * Lancement : dev/test package=proof file=DepositStalePage
 */
class DepositStalePageTest extends ProofFixtureTest {

	public function tearDown(): void {

		parent::tearDown();

		// L'exercice clos par un cas part avec la transaction, le mémo des exercices survit au cas
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Rapproché, joint à une immobilisation, rangé, à la corbeille ou effacé : ni ajout ni retrait. */
	public function testATreatedDepositSaysWhyItsPagesNoLongerChange(): void {

		foreach([
			'rangé dans un dossier' => ['File::proof.deposit', fn(Proof $eProof) => Proof::model()->update($eProof, ['folder' => Proof::INSURANCE])],
			'rapproché d\'une opération bancaire' => ['File::proof.deposit', fn(Proof $eProof) => $this->attachDebit($eProof)],
			'joint à une immobilisation' => ['File::proof.deposit', fn(Proof $eProof) => $this->attachAsset($eProof, $this->createAsset())],
			// Le geste de la comptabilité (`ProofLib::delete()`) selon l'offre met à la corbeille ou efface la ligne : seule la corbeille est jouée
			'à la corbeille' => ['File::proof.deleted', fn(Proof $eProof) => Proof::model()->update($eProof, ['status' => Proof::DELETED, 'deletedAt' => \Clock::datetime()])],
			'effacé en fin de conservation' => ['File::proof.erased', fn(Proof $eProof) => Proof::model()->update($eProof, ['erasedAt' => \Clock::datetime()])],
		] as $state => [$fail, $setState]) {

			foreach([1, 2] as $pages) {

				$label = $state.', '.$pages.' page(s), ';

				$eProof = $this->depositPages($pages);

				$this->assertPageReachesTheContent($eProof, $label.'avant');

				// Sans build() : l'état que laisse un geste de la comptabilité, que le déposant n'a pas
				$setState($eProof);
				$this->keepTransaction($label.'décor');
				$this->connectAs(\structure\Role::DENIED);

				$this->assertRefused($fail, 'doCreateFile', $eProof, $label.'ajout');
				$this->assertRefused($fail, 'doDeleteFile', $eProof, $label.'retrait');

			}

		}

	}

	/** Un rapprochement dans un exercice clos ferme aussi les pages par `Proof::acceptFiles()`, que la route jugeait d'abord. */
	public function testADepositMatchedInAClosedYearSaysItIsMatched(): void {

		$eProof = $this->depositPages(2);

		$this->attachDebit($eProof);

		// Sans build() : l'état que laisse la clôture, sans son écran
		\financialYear\FinancialYear::model()->update($this->getFinancialYear(), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => \Clock::date()]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue($this->reload($eProof)->hasClosedLink(), 'contrôle du décor : son rapprochement est dans un exercice clos');

		$this->connectAs(\structure\Role::DENIED);

		$this->assertRefused('File::proof.deposit', 'doCreateFile', $eProof, 'exercice clos, ajout');
		$this->assertRefused('File::proof.deposit', 'doDeleteFile', $eProof, 'exercice clos, retrait');

	}

	public function testAFullDepositSaysItsLimit(): void {

		$eProof = $this->depositPages(1);

		// Sans quatorze envois : la route ne lit que le compte des pages
		Proof::model()->update($eProof, ['files' => ProofSetting::MAX_FILES - 1]);

		$this->assertPageReachesTheContent($eProof, 'à une page du maximum');

		Proof::model()->update($eProof, ['files' => ProofSetting::MAX_FILES]);

		$this->assertRefused('File::proof.full', 'doCreateFile', $eProof, 'au maximum de pages');

	}

	public function testAPdfSaysItTakesNoPage(): void {

		$this->connectAs(\structure\Role::DENIED);

		$eProof = $this->depositOk();

		$this->assertEquals(Proof::PDF, $eProof['type'], 'contrôle du décor : le justificatif est un PDF');
		$this->assertRefused('File::proof.pdf', 'doCreateFile', $eProof, 'un PDF');

	}

	public function testAFreeDepositLosesItsPages(): void {

		$eProof = $this->depositPages(2);

		$this->assertRemoved($eProof, 1, 'libre, deux pages');
		$this->assertRemoved($eProof, 0, 'libre, dernière page');

	}

	/** Le droit passe avant l'état : l'alerte dirait à un autre membre ce qu'est devenu un dépôt qu'il ne voit pas. */
	public function testAnotherMemberLearnsNothingOfTheState(): void {

		$eProof = $this->depositPages(2);

		// Sans build() : l'auteur d'un dépôt n'est pas une saisie, et ranger est un geste de la comptabilité
		Proof::model()->update($eProof, ['createdBy' => new \user\User(['id' => self::USER + 1]), 'folder' => Proof::INSURANCE]);

		foreach(['doCreateFile', 'doDeleteFile'] as $route) {
			$this->assertEquals(\NotAllowedAction::class, get_class($this->play($route, $eProof)), $route.' du dépôt d\'un autre, refusé par le droit');
		}

	}

	public function testASecondRemovalSaysThePageIsGone(): void {

		$eProof = $this->depositPages(3);
		[$idFirst, $idSecond, $idLast] = FileLib::getByProof($eProof)->getIds();

		$this->assertEquals(\ViewAction::class, get_class($this->remove($idSecond, $eProof['id'])), 'contrôle du décor : le premier retrait passe');

		$before = $this->readRows($eProof);
		$action = $this->remove($idSecond, $eProof['id']);

		$this->assertEquals(['File::page.removed'], $this->getFails($action, 'second retrait'), 'le second dit que la page est déjà retirée');
		$this->assertEquals([$idFirst, $idLast], $this->getShown($action), 'et rend les deux pages qui restent');
		$this->assertEquals($before, $this->readRows($eProof), 'rien n\'est écrit');

	}

	/** Rangé depuis, le dépôt ne change plus : sa page absente se dit pourtant retirée, ce qu'elle est. */
	public function testASecondRemovalOfATreatedDeposit(): void {

		$eProof = $this->depositPages(2);
		$id = FileLib::getByProof($eProof)->last()['id'];

		$this->remove($id, $eProof['id']);

		// Sans build() : ranger est un geste de la comptabilité, que le déposant n'a pas
		Proof::model()->update($eProof, ['folder' => Proof::INSURANCE]);

		$this->assertEquals(['File::page.removed'], $this->getFails($this->remove($id, $eProof['id']), 'dépôt rangé'), 'dépôt rangé, la page est dite retirée');

	}

	/** La dernière page emporte le dépôt, et le second retrait n'a plus ni page ni justificatif en base. */
	public function testASecondRemovalOfTheOnlyPageSaysTheDepositIsGone(): void {

		$eProof = $this->depositPages(1);
		$id = FileLib::getByProof($eProof)->first()['id'];

		$this->remove($id, $eProof['id']);

		$this->assertTrue($this->reload($eProof)->empty(), 'contrôle du décor : le dépôt est parti avec sa page');

		$action = $this->remove($id, $eProof['id']);

		$this->assertEquals(['File::proof.deleted'], $this->getFails($action, 'dépôt parti'), 'le second retrait dit que le dépôt est supprimé');
		$this->assertEquals([], $this->getShown($action), 'et ne rend aucune page');

		// Sans build() : la même suppression, faite par un autre membre
		\securing\Log::model()->whereProof($eProof)->update(['doneBy' => new \user\User(['id' => self::USER + 1])]);

		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($id, $eProof['id'])), 'supprimé par un autre, il reste introuvable');

	}

	/** Ce qui n'est pas à la personne reste refusé comme avant, quel que soit le justificatif qu'elle envoie avec. */
	public function testAPageOfAnotherIsNeverSaidRemoved(): void {

		$eProof = $this->depositPages(1);
		$eProofOther = $this->depositPages(2);

		[$idKept, $idRemoved] = FileLib::getByProof($eProofOther)->getIds();

		$this->remove($idRemoved, $eProofOther['id']);

		$this->assertEquals(['File::page.removed'], $this->getFails($this->remove($idRemoved, $eProofOther['id']), 'son dépôt'), 'contrôle du décor : tant que le dépôt est à la personne, la page est dite retirée');

		// Sans build() : l'auteur d'un dépôt n'est pas une saisie
		Proof::model()->update($eProofOther, ['createdBy' => new \user\User(['id' => self::USER + 1])]);

		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($idRemoved, $eProofOther['id'])), 'une page retirée du dépôt d\'un autre est introuvable');
		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($idRemoved, NULL)), 'sans justificatif, introuvable aussi');
		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($idRemoved, $eProofOther['id'] + 1000)), 'avec un justificatif qui n\'existe pas de même');
		$this->assertEquals(\NotAllowedAction::class, get_class($this->remove($idKept, $eProof['id'])), 'une page du dépôt d\'un autre est refusée par le droit, même envoyée avec un dépôt à soi');

		$this->assertEquals([$idKept], FileLib::getByProof($eProofOther)->getIds(), 'et elle reste en place');

	}

	/** Le geste d'une page : l'ajout au justificatif, ou le retrait de sa dernière page. */
	private function play(string $route, Proof $eProof): \Action {

		$this->keepTransaction($route);

		$input = match($route) {
			'doCreateFile' => ['proof' => (string)$eProof['id'], 'row' => '1', 'page' => '1'],
			'doDeleteFile' => ['id' => (string)FileLib::getByProof($eProof)->last()['id'], 'proof' => (string)$eProof['id']],
		};

		return $this->runPage($route, 'POST', $input, 'proof/mine');

	}

	/** Le retrait tel que l'écran l'envoie, d'une page qui n'est peut-être plus en base. */
	private function remove(int $id, ?int $proofId): \Action {

		$this->keepTransaction('retrait');

		return $this->runPage('doDeleteFile', 'POST', ['id' => (string)$id] + (($proofId === NULL) ? [] : ['proof' => (string)$proofId]), 'proof/mine');

	}

	/** Les pages que la réponse redessine. */
	private function getShown(\Action $action): array {

		$eProof = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->eProof;

		return $eProof->empty() ? [] : $eProof['cFile']->getIds();

	}

	/** Un geste que le produit a annulé n'est suivi d'aucun autre, qui se jugerait sur un décor incomplet. */
	private function keepTransaction(string $label): void {

		if(File::model()->inTransaction() === FALSE) {
			throw new \Exception($label.' : le geste d\'avant a annulé ce qu\'il a écrit');
		}

	}

	/** Le refus par son nom, avec un message, et rien d'écrit. */
	private function assertRefused(string $fail, string $route, Proof $eProof, string $label): void {

		$before = $this->readRows($eProof);

		$this->assertEquals([$fail], $this->getFails($this->play($route, $eProof), $label), $label.' : le refus dit pourquoi');

		$this->assertEquals($before, $this->readRows($eProof), $label.' : rien n\'est écrit');

	}

	/**
	 * Les noms des refus, chacun affiché par un texte de `AlertUi` et non par son nom. Une page ou un dépôt déjà partis
	 * se disent dans la réponse d'un retrait, qui redessine ce qui reste.
	 */
	private function getFails(\Action $action, string $label): array {

		if($action instanceof \FailAction) {
			$fw = $action->getFailWatch();
		} else if($action instanceof \ViewAction) {
			$fw = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->fw;
		} else {
			return [get_class($action)];
		}

		$names = [];

		foreach($fw->format() as [$name, $message]) {

			$this->assertTrue($message !== NULL and $message !== '' and $message !== $name, $label.' : le refus '.$name.' a un message');

			$names[] = $name;

		}

		return $names;

	}

	private function assertPageReachesTheContent(Proof $eProof, string $label): void {
		$this->assertEquals(['File::content.received'], $this->getFails($this->play('doCreateFile', $eProof), $label), $label.' : l\'ajout passe les gardes du justificatif et s\'arrête au fichier absent');
	}

	private function assertRemoved(Proof $eProof, int $files, string $label): void {

		$action = $this->play('doDeleteFile', $eProof);

		$this->assertEquals(\ViewAction::class, get_class($action), $label.' : la page est retirée');
		$this->assertEquals([], $this->getFails($action, $label), $label.' : sans refus');
		$this->assertEquals($files, FileLib::getByProof($eProof)->count(), $label.' : il reste '.$files.' page(s)');

	}

	/** Un dépôt en image de `$pages` pages, fait par un membre qui ne voit pas la comptabilité. */
	private function depositPages(int $pages): Proof {

		$this->keepTransaction('dépôt');
		$this->connectAs(\structure\Role::DENIED);

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');

		for($page = 2; $page <= $pages; $page++) {

			$eFile = new File(['proof' => $eProof]);

			$fw = new \FailWatch();
			$eFile->build(['content'], ['content' => self::getImage('png')], new \PropertyList('create', 'page'));
			$fw->validate();

			FileLib::create($eFile, deposit: TRUE);

		}

		return $eProof;

	}

	private function attachDebit(Proof $eProof): void {

		$fw = $this->attachCashflow($eProof, $this->createBankCashflow(\bank\Cashflow::DEBIT, -42.0, 'Débit de DepositStalePage'));

		$this->assertTrue($fw->ok(), 'contrôle du décor : le justificatif est rapproché, '.json_encode($fw->get()));
		$this->keepTransaction('rapprochement');

	}

	/** Le justificatif et ses pages, tels que la base les porte. */
	private function readRows(Proof $eProof): array {

		return [
			ProofLib::getById($eProof['id'], ['status', 'fileName', 'type', 'size', 'files', 'folder', 'reading', 'erasedAt', 'deletedAt'])->getArrayCopy(),
			array_values(FileLib::getByProof($eProof)->makeArray(fn(File $eFile) => [$eFile['id'], $eFile['position'], $eFile['hash']])),
		];

	}

}
?>
