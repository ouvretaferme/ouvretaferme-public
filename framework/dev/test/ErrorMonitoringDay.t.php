<?php
namespace dev;

require_once __DIR__.'/ErrorMonitoringDayFixture.php';

/**
 * Le nombre d'erreurs écrit à côté de chaque jour de la liste des erreurs : elle s'affiche par pages, le compte dit
 * combien il y a d'erreurs ce jour-là, y compris celles des autres pages. La page de l'administration qui le prépare se
 * juge dans `ErrorMonitoringDayAdmin.t.php`.
 *
 * Toutes les lectures portent un message propre au test, qui les sépare des erreurs réelles de la base.
 *
 * Lancement : dev/test package=dev file=ErrorMonitoringDay
 */
class ErrorMonitoringDayTest extends TransactionTest {

	use ErrorMonitoringDayFixture;

	/** La page montre deux erreurs sur les quatre du jour, qu'elle s'arrête ou commence au milieu de ce jour. */
	public function testADayCountsTheErrorsOfTheOtherPages(): void {

		$this->createError('2001-03-04 23:59:59');
		$this->createError('2001-03-05 00:00:00');
		$this->createError('2001-03-05 08:00:00');
		$this->createError('2001-03-05 12:00:00');
		$this->createError('2001-03-05 23:59:59');
		$this->createError('2001-03-06 00:00:00');

		foreach([
			'la page s\'arrête dans le jour' => [0, 3, ['2001-03-05' => 4, '2001-03-06' => 1]],
			'la page tient dans le jour' => [2, 2, ['2001-03-05' => 4]],
			'la page commence dans le jour' => [3, 3, ['2001-03-04' => 1, '2001-03-05' => 4]]
		] as $case => [$offset, $limit, $expected]) {

			[$cError, $nError] = ErrorMonitoringLib::getLast($offset, $limit, $this->getSearch());

			$this->assertEquals([$limit, 6], [$cError->count(), $nError], $case.' : la page affichée et le total');
			$this->assertDays([Error::OPEN => $expected], ErrorMonitoringLib::countByDay($cError, $this->getSearch()), $case);

		}

	}

	/** Les ouvertes et les validées d'un même jour ont chacune leur titre, et chacune leur compte. */
	public function testOpenAndClosedErrorsAreCountedApart(): void {

		$this->createError('2001-03-05 10:00:00');
		$this->createError('2001-03-05 11:00:00');
		$this->createError('2001-03-02 10:00:00', $this->getClosed('-10 days'));
		$this->createError('2001-03-05 12:00:00', $this->getClosed('-10 days'));
		$this->createError('2001-03-05 13:00:00', $this->getClosed('-29 days'));
		$this->createError('2001-03-05 14:00:00', $this->getClosed('-10 days'));

		// Validée depuis plus de trente jours : la liste ne la montre plus
		$this->createError('2001-03-05 15:00:00', $this->getClosed('-31 days'));

		[$cError] = ErrorMonitoringLib::getLast(0, 100, $this->getSearch());

		$this->assertEquals(6, $cError->count(), 'la liste montre les six erreurs qui ne sont pas trop anciennes');
		$this->assertDays([
			Error::OPEN => ['2001-03-05' => 2],
			Error::CLOSE => ['2001-03-02' => 1, '2001-03-05' => 3]
		], ErrorMonitoringLib::countByDay($cError, $this->getSearch()), 'chaque état a son compte');

	}

	/** Une ouverte et une validée affichées n'ouvrent pas à elles deux une période : chaque état ne compte que ses jours. */
	public function testAStateIsBoundedByItsOwnDays(): void {

		$this->createError('2001-03-06 10:00:00', $this->getClosed('-10 days'));
		$this->createError('2001-03-04 10:00:00', $this->getClosed('-10 days'));
		$this->createError('2001-03-05 11:00:00');
		$this->createError('2001-03-08 10:00:00');

		// La validée du 6 et l'ouverte du 5 sont sur d'autres pages
		[$cError] = ErrorMonitoringLib::getLast(0, 1, $this->getSearch());
		$cError->append(ErrorMonitoringLib::getLast(2, 1, $this->getSearch())[0]->first());

		$this->assertEquals([[Error::OPEN, '2001-03-08'], [Error::CLOSE, '2001-03-04']], $cError->makeArray(fn($eError) => [$eError['status'], substr($eError['createdAt'], 0, 10)]), 'une ouverte et une validée affichées');
		$this->assertDays([
			Error::OPEN => ['2001-03-08' => 1],
			Error::CLOSE => ['2001-03-04' => 1]
		], ErrorMonitoringLib::countByDay($cError, $this->getSearch()), 'chaque état ne compte que ses jours affichés');

	}

	/** Le compte suit la recherche de la liste, critère par critère. */
	public function testTheCountFollowsTheSearch(): void {

		$eUser = new \user\User(['id' => 1]);

		$this->createError('2001-03-05 10:00:00', ['type' => Error::PHP, 'user' => $eUser]);
		$this->createError('2001-03-05 11:00:00', ['type' => Error::PHP]);
		$this->createError('2001-03-05 12:00:00', ['type' => Error::UNEXPECTED]);
		$this->createError('2001-03-05 13:00:00', ['type' => Error::ANDROID]);
		$this->createError('2001-03-05 14:00:00', ['message' => 'zzAutre message '.uniqid()]);

		foreach([
			'sans Unexpected' => [[], 3],
			'avec Unexpected' => [['unexpected' => TRUE], 4],
			'un compte' => [['user' => $eUser], 1],
			'le site' => [['type' => 'web'], 2],
			'l\'application' => [['type' => 'app'], 1]
		] as $case => [$values, $expected]) {

			[$cError, $nError] = ErrorMonitoringLib::getLast(0, 1, $this->getSearch($values));

			$this->assertEquals([1, $expected], [$cError->count(), $nError], $case.' : la page affichée et le total');
			$this->assertDays([Error::OPEN => ['2001-03-05' => $expected]], ErrorMonitoringLib::countByDay($cError, $this->getSearch($values)), $case);

		}

	}

	public function testNothingToCount(): void {
		$this->assertEquals([], ErrorMonitoringLib::countByDay(new \Collection(), $this->getSearch()), 'aucune erreur affichée, aucun compte');
	}

	/** Le titre d'un jour écrit le compte de son jour et de son état, et rien quand la page n'en a pas. */
	public function testEachTitleWritesItsCount(): void {

		$this->createError('2001-03-05 10:00:00');
		$this->createError('2001-03-05 11:00:00');
		$this->createError('2001-03-05 12:00:00');
		$this->createError('2001-03-06 10:00:00');
		$this->createError('2001-03-05 13:00:00', $this->getClosed('-10 days'));
		$this->createError('2001-03-05 14:00:00', $this->getClosed('-10 days'));

		[$cError] = ErrorMonitoringLib::getLast(0, 6, $this->getSearch());

		$this->assertEquals([
			['Mardi 6 mars 2001', '1'],
			['Lundi 5 mars 2001', '3'],
			['Lundi 5 mars 2001 Erreurs validées', '2']
		], $this->getTitles($cError, ErrorMonitoringLib::countByDay($cError, $this->getSearch())), 'chaque titre porte son compte');

		$this->assertEquals(['', '', ''], array_column($this->getTitles($cError, []), 1), 'sans compte, aucun nombre');

	}

	/** Les titres de la liste, dans leur ordre : le jour, puis le nombre écrit au bout. */
	private function getTitles(\Collection $cError, array $days): array {

		$html = new ErrorMonitoringUi()->getErrors($cError, $days, fn(string ...$head): string => '', fn(string $number): string => $number, fn(string ...$action): string => '');

		return array_map(
			fn(\Dom\Element $title) => array_map(fn(\Dom\Element $cell) => trim($cell->textContent), iterator_to_array($title->querySelectorAll('td'))),
			iterator_to_array(\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.tr-title'))
		);

	}

	private function getSearch(array $values = []): \Search {

		return new \Search($values + [
			'message' => $this->message,
			'unexpected' => FALSE,
			'user' => new \user\User(),
			'type' => NULL
		]);

	}

	private function getClosed(string $shift): array {

		return [
			'status' => Error::CLOSE,
			'statusUpdatedAt' => date('Y-m-d H:i:s', strtotime($shift))
		];

	}

}
?>
