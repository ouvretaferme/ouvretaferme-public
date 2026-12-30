<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le point « Examiner {n} sommes encore dues depuis un exercice précédent », par la page de clôture d'un
 * exercice en trésorerie et par sa coche (`financialYear/index:close`, `financialYear/index:doToggleCheck`).
 *
 * La coche dit que chaque somme de la liste est encore due : elle tient d'une visite à l'autre, et tombe quand une somme
 * est réglée en partie, disparait ou s'ajoute. L'explication ne cite le bouton qu'à la personne qui l'a sous les yeux.
 *
 * Ce que la liste retient est dans `journal/ThirdPartyDuePrevious`, ses textes et sa signature dans `ClosingChecks` et
 * `CheckSignature`.
 *
 * Le décor : 2025 et 2026 de F1 en trésorerie, l'horloge posée au 15 janvier 2027 sauf mention.
 *
 * Lancement : dev/test package=financialYear file=ClosingPreviousThirdParty
 */
class ClosingPreviousThirdPartyTest extends \journal\HistoryFixtureTest {

	use \structure\PageReplayFixture;

	const KEY = 'previousThirdParty';
	const OBSERVER = 'decor.f1.observateur@example.org';

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-01-15 10:00:00');

		\user\ConnectionLib::setOnline($this->getUser(\structure\FixtureLib::AUTHOR));
		\structure\Structure::setConnected(\structure\StructureLib::getById(static::STRUCTURE));

		foreach(['2024', '2025', '2026'] as $year) {
			$this->applyRegime($this->financialYearByYear($year), FinancialYear::ACCOUNTING, TRUE, FinancialYear::CASH);
		}

		Check::model()
			->whereFinancialYear($this->financialYearByYear('2026'))
			->delete();

	}

	public function testCheckHoldsUntilASumChanges(): void {

		$eThirdParty = self::thirdParty('Épicerie du décor');

		$eOperation = $this->write('2025', \journal\Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2025', \journal\Operation::DEBIT, 80.00, $eThirdParty);

		$check = $this->getCheck();

		$this->assertEquals([80.00, 217.17], $this->getTotals($check), 'la page liste les deux ventes de 2025');
		$this->assertEquals(ClosingLib::STATUS_WATCH, $check['status'], 'à vérifier');
		$this->assertEquals([NULL, FALSE], [$check['checked'], $check['checkedChanged']], 'pas encore cochée');

		$changes = [
			'réglée en partie' => [fn() => $this->write('2026', \journal\Operation::CREDIT, 100.00, $eThirdParty), [80.00, 117.17]],
			'soldée' => [fn() => $this->write('2026', \journal\Operation::CREDIT, 80.00, $eThirdParty), [117.17]],
			'une somme de plus' => [fn() => $this->write('2025', \journal\Operation::DEBIT, 45.00, self::thirdParty('Garage du décor')), [45.00, 117.17]],
		];

		foreach($changes as $name => [$change, $expected]) {

			$thrown = $this->toggle();
			$this->assertTrue($thrown instanceof \ReloadAction, $name.' : la coche s\'enregistre ('.get_class($thrown).')');

			$check = $this->getCheck();
			$this->assertEquals([TRUE, FALSE], [$check['checked'] !== NULL, $check['checkedChanged']], $name.' : la coche tient avant');

			$change();

			$check = $this->getCheck();
			$this->assertEquals($expected, $this->getTotals($check), $name.' : la liste suit');
			$this->assertEquals([TRUE, TRUE], [$check['checked'] !== NULL, $check['checkedChanged']], $name.' : la coche tombe');

		}

		$this->assertEquals('2025', substr($eOperation['date'], 0, 4), 'contrôle du décor : la vente est de l\'exercice précédent');

	}

	/** L'explication cite « J'ai vérifié » tant que ce bouton est là : ni une fois le point coché, ni avant la fin de l'exercice, ni après sa clôture. */
	public function testExplanationQuotesTheButtonWhenItIsThere(): void {

		$this->write('2025', \journal\Operation::DEBIT, 217.17, self::thirdParty());

		$risk = 'Si cette somme a déjà été payée et enregistrée comme une nouvelle vente ou un nouvel achat, elle est comptée deux fois.';
		$gesture = ' Si elle est encore due, cliquez sur « J\'ai vérifié ».';
		$lost = '</p><p>Une vente qui ne sera jamais payée reste dans cette liste tant que sa perte n\'est pas enregistrée.';

		$this->assertEquals($risk.$gesture.$lost, $this->getDetail(), 'exercice terminé : le risque, puis le geste');

		$this->toggle();
		$this->assertEquals($risk.$lost, $this->getDetail(), 'point coché : le bouton dit « Je n\'ai pas vérifié »');

		$this->write('2025', \journal\Operation::DEBIT, 45.00, self::thirdParty('Garage du décor'));
		$this->assertTrue(str_contains($this->getDetail(), 'cliquez sur « J\'ai vérifié »'), 'une somme de plus : le point est à revoir, le geste revient');

		\journal\Operation::model()->whereDescription('Vente du décor')->whereAmount(45.00)->delete();
		Check::model()->whereFinancialYear($this->financialYearByYear('2026'))->delete();

		$this->setClock('2026-12-26 10:00:00');
		\structure\Structure::setConnected(\structure\StructureLib::getById(static::STRUCTURE));

		$this->assertEquals($risk.$lost, $this->getDetail(), 'exercice en cours : la liste est là, sans le geste');

		$thrown = $this->toggle();
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'et la coche est refusée ('.get_class($thrown).')');
		$this->assertEquals(0, Check::model()->whereFinancialYear($this->financialYearByYear('2026'))->count(), 'sans rien d\'écrit');

		// La vraie clôture exigerait un exercice prêt à clore, seul compte ici le statut qu'elle laisse
		$this->setClock('2027-01-15 10:00:00');
		FinancialYear::model()->update($this->financialYearByYear('2026'), ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-01-15 09:00:00']);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertEquals($risk.$lost, $this->getDetail(), 'exercice clos : la liste se relit, sans le geste');

	}

	/** À l'engagement, la même somme relève de l'ancienneté des tiers : le point de la trésorerie n'y est pas. */
	public function testAccrualHasNoPoint(): void {

		$this->write('2025', \journal\Operation::DEBIT, 217.17, self::thirdParty());
		$this->assertDiffer(NULL, $this->getCheck(), 'en trésorerie, le point est là');

		$this->applyRegime($this->financialYearByYear('2026'), FinancialYear::ACCOUNTING, TRUE, FinancialYear::ACCRUAL);
		$this->assertEquals(NULL, $this->getCheck(), 'à l\'engagement, non');

	}

	/** Une association qui a un solde au 108 clôt sans compte 101 : les deux points sont sur sa page, et la liste ne prend pas ce solde. */
	public function testAssociationWithAnEndowmentKeepsItsList(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		FinancialYear::model()->update($eFinancialYear, [
			'plan' => FinancialYear::ASSOCIATION,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE,
		]);

		\account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->or(
				fn() => $this->whereClass('LIKE', '101%'),
				fn() => $this->whereClass('108')
			)
			->delete();

		$eAccount = new \account\Account([
			'class' => '108',
			'description' => 'Dotations consomptibles',
			'financialYear' => $eFinancialYear,
			'custom' => FALSE,
			'visible' => TRUE,
			'status' => \account\Account::ACTIVE,
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);
		\account\Account::model()->insert($eAccount);

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);
		FinancialYearLib::deleteCache($this->eStructure);

		$eThirdParty = self::thirdParty();

		$this->write('2025', \journal\Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2026', \journal\Operation::CREDIT, 180.00, $eThirdParty, '108');

		$checks = array_column($this->getChecks(), NULL, 'key');

		$this->assertEquals(-180.00, $checks['endowmentAccount']['amount'] ?? NULL, 'le solde du 108 est à vérifier');
		$this->assertEquals([217.17], $this->getTotals($checks[self::KEY] ?? ['previousThirdParties' => []]), 'la vente de 2025 est encore due, et le 108 du même tiers ne la solde pas');

	}

	/** Les noms des clients et ce qu'ils doivent ne se lisent pas sans le droit de gérer la comptabilité. */
	public function testMemberWithoutTheRightIsRefused(): void {

		$this->write('2025', \journal\Operation::DEBIT, 217.17, self::thirdParty());

		$this->assertTrue($this->close(\structure\FixtureLib::AUTHOR) instanceof \ViewAction, 'la personne qui gère la comptabilité ouvre la page');

		$thrown = $this->close(self::OBSERVER);
		$this->assertTrue($thrown instanceof \NotAllowedAction, 'un membre qui ne la gère pas est refusé ('.get_class($thrown).')');

		$thrown = $this->toggle(self::OBSERVER);
		$this->assertTrue($thrown instanceof \NotAllowedAction, 'sa coche aussi ('.get_class($thrown).')');
		$this->assertEquals(0, Check::model()->whereFinancialYear($this->financialYearByYear('2026'))->count(), 'sans rien d\'écrit');

		$this->toggle();
		$this->assertEquals(1, Check::model()->whereFinancialYear($this->financialYearByYear('2026'))->count(), 'la même coche passe pour la personne qui la gère');

	}

	private function getCheck(): ?array {
		return array_find($this->getChecks(), fn(array $check) => $check['key'] === self::KEY);
	}

	private function getChecks(): array {

		$data = new \stdClass();
		$thrown = $this->close(\structure\FixtureLib::AUTHOR, $data);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page de clôture s\'affiche ('.get_class($thrown).')');

		return $data->checks;

	}

	private function getDetail(): string {
		return FinancialYearUi::getCheckDetail($this->getCheck(), $this->financialYearByYear('2026'));
	}

	/** Dans l'ordre des montants : celui de la page est éprouvé avec la lecture. */
	private function getTotals(array $check): array {

		$totals = array_column($check['previousThirdParties'], 'total');
		sort($totals);

		return $totals;

	}

	private function close(string $email, ?\stdClass $data = NULL): \Throwable {
		return $this->replayPage('financialYear/index', 'close', 'GET', $this->getUser($email), $this->getInput(), data: $data);
	}

	private function toggle(string $email = \structure\FixtureLib::AUTHOR): \Throwable {
		return $this->replayPage('financialYear/index', 'doToggleCheck', 'POST', $this->getUser($email), ['checkKey' => self::KEY, 'verified' => '1'] + $this->getInput());
	}

	private function getInput(): array {

		return [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$this->financialYearByYear('2026')['id'],
		];

	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	/** Une ligne, au 411 par défaut. Sans build() : 2025 est clos, et la saisie n'y écrit plus. */
	private function write(string $year, string $type, float $amount, \thirdParty\ThirdParty $eThirdParty, string $class = '411'): \journal\Operation {

		$eOperation = new \journal\Operation([
			'financialYear' => $this->financialYearByYear($year),
			'accountNumber' => $class,
			'accountLabel' => \account\AccountLabelLib::pad($class),
			'thirdParty' => $eThirdParty,
			'date' => $year.'-12-20',
			'occurredAt' => $year.'-12-20',
			'description' => 'Vente du décor',
			'document' => 'D-1',
			'documentDate' => $year.'-12-20',
			'amount' => $amount,
			'type' => $type,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		\journal\Operation::model()->insert($eOperation);

		return $eOperation;

	}

}
?>
