<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * La marche « La période » d'un contrat redemande son calendrier à chaque borne et à chaque rythme. Il est celui de la dernière
 * demande, quel que soit l'ordre des réponses. Une borne garde les cases touchées à la main, un rythme les oublie, même quand
 * une borne change avant sa réponse.
 *
 * Sans base : le calendrier passe par l'interface, sur trois jeudis. Le formulaire de la marche demande la structure et son
 * producteur : il est réduit aux deux bornes et au rythme.
 *
 * Lancement : dev/test package=amap file=ContractPeriodLatest
 */
class ContractPeriodLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testCalendarIsTheOneOfTheLastPeriod(): void {

		$this->assertEquals([['2027-03-04', '2027-03-11'], ['1', '2']], $this->play('
			type(get(`[name="startAt"]`), "2027-03-04");
			type(get(`[name="startAt"]`), "2027-03-11");
			await answer(1, answers.two);
			await answer(0, answers.three);
			return [getAsked("startAt"), getShown()];
		'), 'le calendrier d\'une première borne, arrivé après, ne remplace pas celui de la seconde');

	}

	public function testBoundKeepsTheUncheckedDate(): void {

		$this->assertEquals([[['2']]], $this->play('
			click(getDate(2));
			type(get(`[name="startAt"]`), "2027-03-04");
			return [getUnchecked()];
		'), 'une borne changée part avec la date décochée à la main');

	}

	public function testRhythmStillForgetsTheUncheckedDateBeforeItsAnswer(): void {

		$this->assertEquals([[[], [], ['1']]], $this->play('
			click(getDate(2));
			choose(get(`[name="datesFrequency"]`), "'.Producer::W2.'");
			type(get(`[name="startAt"]`), "2027-03-04");
			await answer(1, answers.two);
			click(getDate(1));
			type(get(`[name="startAt"]`), "2027-03-11");
			return [getUnchecked()];
		'), 'une borne changée juste après le rythme n\'emporte pas la date décochée sous l\'ancien, et les suivantes gardent de nouveau les leurs');

	}

	private function play(string $scenario): ?array {

		$getCalendar = function(int ...$distributions): string {

			$dates = array_fill_keys($distributions, ['weekday' => 4, 'weekdayRhythm' => 4, 'day' => 4, 'isRhythm' => TRUE, 'isLocked' => FALSE, 'isSkipped' => FALSE, 'isChecked' => TRUE]);

			return new ContractUi()->getTunnelCalendar([
				'months' => ['2027-03' => $dates], 'total' => count($dates), 'checked' => count($dates), 'open' => count($dates), 'locked' => 0, 'last' => '2027-03-18',
			], Contract::AMAP);

		};

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/contract:doCreate', ['data-calendar-url' => '/calendrier']);
			$h .= $form->date('startAt', '2027-03-01').$form->date('endAt', '2027-03-31');
			$h .= $form->select('datesFrequency', [Producer::W1 => 'Chaque semaine', Producer::W2 => 'Une semaine sur deux'], Producer::W1);
			$h .= $getCalendar(1, 2, 3);
			$h .= $form->submit('Continuer');
		$h .= $form->close();

		$getAnswer = fn(int ...$distributions): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#amap-contract-held-calendar')->outerHtml($getCalendar(...$distributions)));

		return $this->playScreen(
			['commercialisation/amap/static/js/distribution.js', 'commercialisation/amap/static/js/contract.js'],
			['period' => $h],
			['two' => $getAnswer(1, 2), 'three' => $getAnswer(1, 2, 3)],
			'
				const getDate = distribution => get(`[name="distributions[]"][value="${distribution}"]`);
				const getShown = () => [...document.querySelectorAll(`[name="distributions[]"]`)].map(field => field.value);
				const getParameters = () => requests.map(({url}) => new URL(url, "https://www.dev").searchParams);
				const getAsked = name => getParameters().map(parameters => parameters.get(name));
				const getUnchecked = () => getParameters().map(parameters => parameters.getAll("distributionsUnchecked[]"));
				open(screens.period);
				'.$scenario
		);

	}

}
?>
