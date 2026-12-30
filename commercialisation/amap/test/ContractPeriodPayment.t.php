<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les échéances d'un contrat à l'échéancier, posées sous le calendrier de la marche « La période », suivent les distributions
 * cochées et non celles du chargement.
 *
 * Ce qui s'y prouve :
 * 1. ouverte sur une période sans distribution, la marche demandait « Il en faut au moins une » sans un seul bouton, et les boutons
 *    ne revenaient pas une fois la période changée ;
 * 2. « Une échéance par mois » posait les dates de la période d'avant, ou celle d'une distribution décochée ;
 * 3. le nombre d'échéances restait borné par les distributions du chargement ;
 * 4. une échéance déjà posée se perdait de vue quand plus rien n'est coché.
 *
 * Sans base : le calendrier et le champ passent par l'interface, sur deux jeudis de mars et un d'avril.
 *
 * Lancement : dev/test package=amap file=ContractPeriodPayment
 */
class ContractPeriodPaymentTest extends \Test {

	use \util\ScreenNodeFixture;

	const MARCH_4 = 1;
	const MARCH_11 = 2;
	const APRIL_1 = 3;

	public function testTheFieldComesWithTheDistributions(): void {

		$this->assertEquals([FALSE, TRUE, TRUE, TRUE], $this->play([], NULL, '
			const before = isShown(group());
			type(get(`[name="endAt"]`), "2027-04-30");
			await answer(0, answers.three);
			return [before, isShown(group()), isShown(add()), isShown(monthly())];
		'), 'les boutons ne suivent pas une période qui gagne des distributions');

	}

	public function testOnePerMonthTakesTheFirstCheckedOfEachMonth(): void {

		$this->assertEquals([['2027-03-04', '2027-04-01'], ['2027-03-11', '2027-04-01']], $this->play([self::MARCH_4, self::MARCH_11, self::APRIL_1], NULL, '
			click(getDate('.self::MARCH_4.'));
			click(monthly());
			const without = getLines();
			click(getDate('.self::MARCH_4.'));
			click(monthly());
			return [getLines(), without];
		'), 'une échéance par mois ne tombe pas sur la première distribution cochée du mois');

	}

	public function testTheCheckedDistributionsBoundTheLines(): void {

		$this->assertEquals([TRUE, FALSE, TRUE], $this->play([self::MARCH_4, self::MARCH_11], NULL, '
			click(add());
			const one = isShown(add());
			click(getDate('.self::MARCH_4.'));
			const bounded = isShown(add());
			click(getDate('.self::MARCH_4.'));
			return [one, bounded, isShown(add())];
		'), 'le nombre d\'échéances ne se borne pas aux distributions cochées');

	}

	public function testAPlacedDateStaysInView(): void {

		$this->assertEquals([TRUE, FALSE, ['2027-03-04']], $this->play([self::MARCH_4], ['2027-03-04'], '
			click(getDate('.self::MARCH_4.'));
			return [isShown(group()), isShown(monthly()), getLines()];
		'), 'une échéance posée disparait avec la dernière distribution cochée');

	}

	/**
	 * Ouvre la marche sur les distributions `$distributions`, toutes cochées, et les échéances `$paymentDates`. La réponse
	 * `three` rend les trois jeudis.
	 */
	private function play(array $distributions, ?array $paymentDates, string $scenario): ?array {

		$dates = [
			self::MARCH_4 => '2027-03-04',
			self::MARCH_11 => '2027-03-11',
			self::APRIL_1 => '2027-04-01'
		];

		$getCalendar = function(array $distributions) use ($dates): string {

			$months = [];

			foreach($distributions as $distribution) {
				$months[substr($dates[$distribution], 0, 7)][$distribution] = [
					'weekday' => 4, 'weekdayRhythm' => 4, 'day' => (int)substr($dates[$distribution], 8), 'isRhythm' => TRUE, 'isLocked' => FALSE, 'isSkipped' => FALSE, 'isChecked' => TRUE
				];
			}

			$count = count($distributions);

			return new ContractUi()->getTunnelCalendar([
				'months' => $months, 'total' => $count, 'checked' => $count, 'open' => $count, 'locked' => 0, 'last' => NULL, 'isUnheld' => FALSE
			], Contract::PRODUCER);

		};

		$cDistribution = new \Collection();
		$monthly = [];

		foreach($distributions as $distribution) {
			$cDistribution[$distribution] = new Distribution(['id' => $distribution, 'shopDate' => new \shop\Date(['deliveryDate' => $dates[$distribution]])]);
			$monthly[substr($dates[$distribution], 0, 7)] ??= $dates[$distribution];
		}

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/contract:doUpdatePeriod', ['data-calendar-url' => '/calendrier']);
			$h .= $form->date('startAt', '2027-03-01').$form->date('endAt', '2027-03-31');
			$h .= $form->select('datesFrequency', [Producer::W1 => 'Chaque semaine'], Producer::W1);
			$h .= $getCalendar($distributions);
			$h .= $form->dynamicGroups(new Contract([
				'id' => 1,
				'status' => Contract::DRAFT,
				'paymentMode' => Contract::SCHEDULE,
				'paymentDates' => $paymentDates,
				'paymentDatesMonthly' => array_values($monthly),
				'cDistribution' => $cDistribution
			]), ['paymentDates']);
			$h .= $form->submit('Continuer');
		$h .= $form->close();

		return $this->playScreen(
			['commercialisation/amap/static/js/distribution.js', 'commercialisation/amap/static/js/contractPayment.js', 'commercialisation/amap/static/js/contract.js'],
			['period' => $h],
			['three' => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#amap-contract-held-calendar')->outerHtml($getCalendar(array_keys($dates))))],
			'
				const getDate = distribution => get(`[name="distributions[]"][value="${distribution}"]`);
				const group = () => get(`[data-wrapper="paymentDates"]`);
				const add = () => get("#amap-contract-payment-add");
				const monthly = () => get("#amap-contract-payment-monthly");
				const isShown = node => node.classList.contains("hide") === false;
				const getLines = () => [...document.querySelectorAll(`.amap-contract-payment-line input[type="date"]`)].map(field => field.value);
				open(screens.period);

				// Le document simulé ne rend pas le HTML d\'un gabarit : la ligne se clone depuis son contenu
				const lines = get("#amap-contract-payment-lines");
				const template = get("#amap-contract-payment-template");
				Object.defineProperty(template, "innerHTML", {get: () => template.content});
				Object.defineProperty(lines, "lastElementChild", {get: () => lines.getElements().at(-1)});
				lines.insertAdjacentHTML = (position, content) => lines.append(content.cloneNode());

				'.$scenario
		);

	}

}
?>
