<?php
namespace loan;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');
require_once(LIME_DIRECTORY.'/main/main/test/PhoneFixture.php');

/**
 * La fiche d'un emprunt : chaque caractéristique sur sa rangée, au téléphone et au bureau, et les gestes de l'ancien menu,
 * chacun à son adresse.
 *
 * 24 000 € à 0 % en 24 mensualités de 1 000 € à partir du 15/01/2025, lus le 23/10/2026 : 22 échéances sont passées et
 * 2 000 € restent dus.
 *
 * Structure F1 du décor : un membre qui consulte sans écrire, 2026 ouvert.
 *
 * Lancement : dev/test package=loan file=PhoneLoan
 */
class PhoneLoanTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	const EMAIL_OBSERVER = 'decor.f1.observateur@example.org';

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-10-23 12:00:00');

	}

	public function testARunningLoanSaysItsTerms(): void {

		$this->assertEquals([
			'Compte' => '16410000 '.$this->getAccountName(),
			'Capital emprunté' => '24 000,00 € débloqué le 01/01/2025',
			'Taux' => '0,00 % échéances constantes',
			'Échéances' => '24 mensuelles, du 15/01/2025 au 15/12/2026',
			'Prélèvements' => 'Choisir le compte bancaire',
			'Banque' => 'Choisir la banque',
			'Assurance' => '12,40 € par échéance',
			'Frais de dossier' => '250,00 €',
			'Capital restant dû' => '2 000,00 € aujourd\'hui',
			'Prochaine échéance' => '1 012,40 € le 15/11/2026',
		], $this->readRecord($this->createLoan(['insurance' => '12.40', 'fees' => '250'])));

	}

	/** Un différé, un taux recalé et un emprunt terminé ont leur mot sur la rangée qu'ils précisent. */
	public function testTheDetailsStayOnTheirRow(): void {

		$record = $this->readRecord($this->createLoan(['deferral' => '3', 'deferralType' => Loan::PARTIAL]));
		$this->assertTrue(str_ends_with($record['Échéances'] ?? '', '· dont 3 de différé partiel'), $record['Échéances'] ?? 'absent');

		$eLoan = $this->createLoan(['rate' => '3.5']);

		// Sans build() : le cas ne lit que la rangée du taux, pas ce que le recalage accepte
		$this->writeAsAdmin(fn() => RealignmentLib::create(new Realignment(['id' => NULL, 'loan' => LoanLib::getById($eLoan['id']), 'date' => '2026-01-20', 'capital' => 11000.0, 'rate' => 2.0, 'dues' => NULL])));

		$this->assertEquals('2,00 % échéances constantes · 3,50 % au contrat', $this->readRecord($eLoan)['Taux'] ?? NULL);

		$this->setClock('2027-03-01 12:00:00');
		$record = $this->readRecord($this->createLoan());

		$this->assertEquals('15/12/2026', $record['Remboursé'] ?? NULL);
		$this->assertFalse(isset($record['Prochaine échéance']) or isset($record['Capital restant dû']), 'plus rien n\'est dû');

	}

	/** Un emprunt envisagé n'a pas de prélèvements, et sa première échéance est à venir. */
	public function testAPlannedLoanHasNoDirectDebit(): void {

		$record = $this->readRecord($this->createLoan(['status' => Loan::PLANNED, 'accountLabel' => '', 'releasedAt' => '2027-01-01', 'firstDueAt' => '2027-01-15']));

		$this->assertEquals(['Aucun', '1 000,00 € le 15/01/2027', FALSE], [$record['Compte'] ?? NULL, $record['Première échéance'] ?? NULL, isset($record['Prélèvements'])]);

	}

	/** Sans plan comptable, ni compte ni prélèvements ni banque. */
	public function testTheCashReceiptsBookHasNoAccount(): void {

		$eLoan = $this->createLoan();

		$this->assertEquals(['Compte', 'Capital emprunté', 'Taux', 'Échéances', 'Prélèvements', 'Banque', 'Capital restant dû', 'Prochaine échéance'], array_keys($this->readRecord($eLoan)));

		$this->applyRegime($this->findFinancialYearByYear('2026'), \financialYear\FinancialYear::CASH_RECEIPTS, FALSE);

		$this->assertEquals(['Capital emprunté', 'Taux', 'Échéances', 'Capital restant dû', 'Prochaine échéance'], array_keys($this->readRecord($eLoan)));

	}

	public function testEveryGestureIsOffered(): void {

		$gestures = $this->readGestures($this->createLoan());

		$this->assertEquals([
			['Modifier' => '/loan/:update'],
			['Recaler' => '/loan/realignment:create', 'Solder' => '/loan/:settle', 'Supprimer' => '/loan/:doDelete'],
		], $gestures);

	}

	/** Qui consulte sans écrire n'a ni geste, ni bouton à la place d'une valeur absente. */
	public function testAnObserverHasNoGesture(): void {

		$eLoan = $this->createLoan();
		$eUser = \user\UserLib::getByEmail(self::EMAIL_OBSERVER);
		$cMember = \structure\MemberLib::getActiveByUser($eUser);

		if($this->assertDecorPresent($cMember->offsetExists(static::STRUCTURE), 'le compte '.self::EMAIL_OBSERVER.' de F1') === FALSE) {
			return;
		}

		// Le rôle change dans les seules adhésions que ce processus garde en mémoire
		$cMember[static::STRUCTURE]['role']['accounting'] = \structure\Role::LIMITED;

		try {

			$this->assertEquals([[], []], $this->readGestures($eLoan, $eUser));

			$record = $this->readRecord($eLoan, $eUser);
			$this->assertEquals(['Aucun', 'Aucune'], [$record['Prélèvements'] ?? NULL, $record['Banque'] ?? NULL]);

		} finally {
			\structure\MemberLib::clearCache();
		}

	}

	private function createLoan(array $input = []): Loan {

		$eLoan = new Loan(['eFinancialYear' => LoanLib::getFinancialYear(\structure\Structure::getConnected())]);

		$fw = new \FailWatch();

		$eLoan->build(LoanLib::getPropertiesCreate()($eLoan), $input + [
			'name' => 'Prêt tracteur',
			'status' => Loan::SIGNED,
			'accountLabel' => '16410000',
			'capital' => '24000',
			'releasedAt' => '2025-01-01',
			'firstDueAt' => '2025-01-15',
			'frequency' => Loan::MONTHLY,
			'dues' => '24',
			'rate' => '0',
			'method' => Loan::CONSTANT_PAYMENT,
			'deferral' => '0',
			'deferralType' => '',
			'insurance' => '',
			'fees' => '',
			'knownAt' => '',
			'knownCapital' => '',
		]);

		$this->assertTrue($fw->ok(), 'l\'emprunt se crée sans refus ('.implode(', ', array_column($fw->get(), 1)).')');

		$this->writeAsAdmin(fn() => LoanLib::create($eLoan));

		return $eLoan;

	}

	/** Un emprunt et son recalage gardent leur auteur. */
	private function writeAsAdmin(\Closure $write): void {

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getAdmin());

		try {
			$write();
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	private function getAdmin(): \user\User {
		return \user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get();
	}

	private function getAccountName(): string {
		return \account\AccountLib::getLongestPrefix('16410000', LoanLib::getFinancialYear(\structure\Structure::getConnected()))['description'];
	}

	/** La fiche telle que sa page la prépare et que sa vue l'écrit. */
	private function getPage(Loan $eLoan, \user\User $eUser): string {

		$data = new \stdClass();

		$thrown = $this->replayPage('loan/index', '/@/emprunt/{id}', 'GET', $eUser, ['structure' => static::STRUCTURE, 'id' => $eLoan['id']], data: $data);

		$this->assertEquals(\ViewAction::class, $thrown::class, 'la fiche s\'affiche : '.$this->describeThrown($thrown));

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {
			return new LoanUi()->getRead($data->e, $data->acceptAccount);
		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Les rangées de la fiche, les mêmes au téléphone et au bureau. */
	private function readRecord(Loan $eLoan, \user\User $eUser = new \user\User()): array {

		$h = $this->getPage($eLoan, $eUser->empty() ? $this->getAdmin() : $eUser);
		$read = [];

		foreach([$this->getPhoneDocument($h), $this->getDesktopDocument($h)] as $document) {

			$items = [];

			foreach($document->querySelector('.util-record-list')->children as $item) {
				$items[$this->clean($item->querySelector('.util-record-label')->textContent)] = $this->clean(implode(' ', array_map(fn(\Dom\Node $node) => $node->textContent, iterator_to_array($item->querySelector('.util-record-value')->childNodes))));
			}

			$read[] = $items;

		}

		$this->assertEquals($read[0], $read[1], 'la même fiche au téléphone et au bureau');

		return $read[0];

	}

	/** Les gestes, chacun son adresse : ceux des disques, puis ceux de « Plus d'actions ». */
	private function readGestures(Loan $eLoan, \user\User $eUser = new \user\User()): array {

		$document = $this->getServedDocument($this->getPage($eLoan, $eUser->empty() ? $this->getAdmin() : $eUser));
		$read = [];

		foreach(['.util-discs > .util-disc-link:not([data-dropdown])', '.util-discs > .dropdown-list > .dropdown-item'] as $selector) {

			$gestures = [];

			foreach($document->querySelectorAll($selector) as $a) {
				$gestures[$this->clean($a->textContent)] = preg_replace('#^.*(/loan/[^?&]*).*$#', '$1', $a->getAttribute('href') ?? $a->getAttribute('data-ajax') ?? '');
			}

			$read[] = $gestures;

		}

		return $read;

	}

	private function clean(string $text): string {
		return trim(preg_replace('/[\s\x{00a0}\x{202f}]+/u', ' ', $text));
	}

}
?>
