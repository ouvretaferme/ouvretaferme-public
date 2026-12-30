<?php
namespace shop;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Programmer des dates de livraison » montre les dates que le rythme et la période choisis vont créer. Ce calendrier est
 * celui du dernier choix, quel que soit l'ordre des réponses, et une date décochée le reste.
 *
 * Sans base : le calendrier est fait à la main, le panneau et la réponse passent par l'interface.
 *
 * Lancement : dev/test package=shop file=CollectionCalendarLatest
 */
class CollectionCalendarLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testDatesAreTheOnesOfTheLastPeriod(): void {

		$this->assertEquals([['2027-01-14', '2027-01-21'], ['2027-01-07', '2027-01-14', '2027-01-21'], 'Créer 3 dates de livraison'], $this->play('
			type(get(`[name="periodEnd"]`), "2027-01-14");
			type(get(`[name="periodEnd"]`), "2027-01-21");
			await answer(1, answers.three);
			await answer(0, answers.two);
			return [requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("periodEnd")), getDates(), get(`[type="submit"]`).textContent];
		'), 'le calendrier de deux semaines, arrivé après, ne remplace pas celui de trois');

	}

	public function testUncheckedDateStaysUnchecked(): void {

		$this->assertEquals([['2027-01-14', '2027-01-21'], 'Créer 2 dates de livraison'], $this->play('
			type(get(`[name="periodEnd"]`), "2027-01-21");
			click(get(`[name="dates[]"][value="2027-01-07"]`));
			await answer(0, answers.three);
			return [getDates(), get(`[type="submit"]`).textContent];
		'), 'une date décochée pendant que le calendrier se refait n\'y revient pas');

	}

	private function play(string $scenario): ?array {

		$panel = new DateUi()->createCollection(
			new Date([
				'structure' => new \structure\Structure(),
				'shop' => new Shop(['id' => PHP_INT_MAX, 'shared' => TRUE, 'hasPoint' => FALSE]),
				'cCatalog' => new \Collection(),
				'ccPoint' => new \Collection()
			]),
			[4 => ['orderStartDays' => 6, 'orderStartWeekday' => 5, 'orderStartHour' => '08:00', 'orderEndDays' => 1, 'orderEndWeekday' => 3, 'orderEndHour' => '20:00', 'recent' => TRUE]],
			$this->getCalendar('2027-01-07'), []
		);

		$getAnswer = fn(string ...$dates): array => $this->getScreenAnswer('shop/date', 'getCollectionCalendar', ['calendar' => $this->getCalendar(...$dates)]);

		return $this->playScreen(
			['commercialisation/shop/static/js/manage.js'],
			['collection' => $panel->body],
			['two' => $getAnswer('2027-01-07', '2027-01-14'), 'three' => $getAnswer('2027-01-07', '2027-01-14', '2027-01-21')],
			'
				const getDates = () => [...document.querySelectorAll(`[name="dates[]"]:checked`)].map(({value}) => value);

				open(screens.collection);
			'.$scenario
		);

	}

	/** Le calendrier de `$dates`, des jeudis de janvier 2027 tous libres et cochés. */
	private function getCalendar(string ...$dates): array {

		return [
			'periodStart' => '2027-01-07', 'periodEnd' => end($dates), 'periodFailure' => NULL,
			'frequency' => \series\Repeat::W1, 'days' => [4],
			'dates' => $dates, 'datesOpen' => $dates, 'datesChecked' => $dates, 'datesClosed' => [], 'datesOccupied' => [],
			'months' => ['2027-01' => array_combine($dates, array_map(fn(string $date): array => [
				'weekday' => 4, 'day' => (int)substr($date, -2),
				'isOccupied' => FALSE, 'isClosed' => FALSE, 'isUnchecked' => FALSE, 'isEditable' => FALSE, 'isCanceled' => FALSE
			], $dates))]
		];

	}

}
?>
