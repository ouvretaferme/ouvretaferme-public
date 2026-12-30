<?php
namespace series;

class AnalyzeUi {

	public function __construct() {

		\Asset::css('main', 'chart.css');
		\Asset::js('main', 'chart.js');

		\Asset::css('series', 'analyze.css');
		\Asset::css('series', 'series.css');

	}

	public function getPeriod(int $year, \Collection $cWorkingTimeMonth, \Collection $cWorkingTimeMonthBefore, \Collection $cWorkingTimeWeek, \Collection $cWorkingTimeWeekBefore): string {

		if($cWorkingTimeMonth->empty()) {
			$h = \main\DesignUi::getEmpty(s("La saisonnalité du travail sera disponible lorsque vous aurez renseigné du temps de travail réel cette année."));
			return $h;
		}

		$h = '<h2>'.s("Temps de travail mensuel").'</h2>';
		$h .= $this->getPeriodMonthChart($cWorkingTimeMonth, $year, $cWorkingTimeMonthBefore, $year - 1);

		$h .= '<h2>'.s("Temps de travail hebdomadaire").'</h2>';
		$h .= $this->getPeriodWeekChart($cWorkingTimeWeek, $year, $cWorkingTimeWeekBefore, $year - 1);

		return $h;

	}


	/**
	 * La case d'un mois sans valeur dans une grille sur douze mois de l'année `$year`. Un mois à venir n'a pas encore de valeur
	 * à écrire : sa case reste vide. Un mois passé sans valeur écrit le tiret. Sans année, la grille ne dit pas de quel mois
	 * elle parle et aucun mois n'est à venir. Le temps se range par date, l'année est l'année civile.
	 */
	private function getMonthNone(?int $year, int $month): string {

		return ($year !== NULL and sprintf('%04d-%02d', $year, $month) > \Clock::month()) ? '' : \util\TextUi::none();

	}

	public function getPeriodMonthTable(\Collection $cTimesheetMonth, \Collection $cTimesheetUser = new \Collection(), ?int $year = NULL): string {

		$globalTime = $cTimesheetMonth->sum('timeTotal');

		if($cTimesheetUser->empty()) {
			$columns = 0;
		} else {

			$maxColumns = 4;
			$userColumns = ($cTimesheetUser->count() > $maxColumns) ? $maxColumns - 1 : $cTimesheetUser->count();
			$cTimesheetUserSlice = $cTimesheetUser->slice(0, $userColumns);
			$columns = ($cTimesheetUser->count() >= $maxColumns) ? $maxColumns : $cTimesheetUser->count();

		}

		$people = ($columns > 0) ? $this->getPeopleHead($cTimesheetUserSlice, $cTimesheetUser->count() > $maxColumns) : '';

		$h = '<div'.($columns > 0 ? '' : ' class="stick-xs"').'>';

			$h .= '<table class="analyze-values '.($columns > 0 ? 'util-table-stack util-list-cards util-table-stack-equal util-table-stack-equal-head' : 'tr-even').'">';

				$h .= '<thead>';
					if($columns > 0) {
						$h .= '<tr class="util-table-stack-head util-table-stack-card-only">'.$people.'</tr>';
					}
					$h .= '<tr>';
						$h .= '<th>'.s("Mois").'</th>';
						$h .= '<th class="text-end">'.s("Temps passé").'</th>';
						$h .= '<th></th>';
						$h .= $people;
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					for($month = 1; $month <= 12; $month++) {

						if($cTimesheetMonth->offsetExists($month)) {
							$time = $cTimesheetMonth[$month]['timeTotal'];
						} else {
							$time = NULL;
						}

						$h .= '<tr>';
							$h .= '<td class="util-list-subject">';
								$h .= ucfirst(\util\DateUi::getMonthName($month));
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								if($time !== NULL) {
									$h .= \series\TaskUi::convertTime($time);
								} else {
									$h .= $this->getMonthNone($year, $month);
								}
							$h .= '</td>';
							$h .= '<td class="util-table-stack-action util-table-stack-action-text">';
								if($time !== NULL) {
									$h .= '<div class="util-annotation">';
										$h .= \util\TextUi::pc($time / $globalTime * 100, 0);
									$h .= '</div>';
								}
							$h .= '</td>';

							if($time !== NULL and $columns > 0) {

								$cTimesheet = $cTimesheetMonth[$month]['cTimesheetUser'];
								$totalTime = 0;

								foreach($cTimesheetUserSlice as $eTimesheetSlice) {

									$user = $eTimesheetSlice['user']['id'];

									if($cTimesheet->offsetExists($user)) {

										$userTime = $cTimesheet[$user]['timeTotal'];

										$h .= '<td class="text-end" data-label="'.$eTimesheetSlice['user']->getName().'">';
											$h .= TaskUi::convertTime($userTime);
										$h .= '</td>';

										$totalTime += $userTime;

									} else {
										$h .= '<td class="text-end" data-label="'.$eTimesheetSlice['user']->getName().'">'.$this->getMonthNone($year, $month).'</td>';
									}

								}

								if($cTimesheetUser->count() > $maxColumns) {

									$remainingTime = $time - $totalTime;

									$h .= '<td class="text-end" data-label="'.s("Autres").'">';
										if($remainingTime > 0) {
											$h .= TaskUi::convertTime($remainingTime);
										} else {
											$h .= \util\TextUi::none();
										}
									$h .= '</td>';

								}

							} else {
								// Un mois sans temps n'a rien à partager entre les personnes : au téléphone, il tient sur une rangée
								$h .= str_repeat('<td class="text-end util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>', $columns);
							}

						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold">';

						$h .= '<td class="util-list-subject">';
							$h .= s("Total");
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= TaskUi::convertTime($globalTime);
						$h .= '</td>';
						$h .= '<td></td>';

						if($columns > 0) {

							foreach($cTimesheetUserSlice as $eTimesheet) {
								$h .= '<td class="text-end" data-label="'.$eTimesheet['user']->getName().'">'.TaskUi::convertTime($eTimesheet['timeTotal']).'</td>';
							}

							if($cTimesheetUser->count() > $maxColumns) {

								$remainingTime = $globalTime - $cTimesheetUserSlice->sum('timeTotal');
								$h .= '<td class="text-end" data-label="'.s("Autres").'">'.TaskUi::convertTime($remainingTime).'</td>';

							}

						}

					$h .= '</tr>';

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les intitulés des colonnes d'un tableau qui donne le temps de chaque personne, sa vignette ou « Autres » : ceux du
	 * bureau, et au téléphone la tête des cartes, qui les porte une fois (util-table-stack-equal-head).
	 */
	protected function getPeopleHead(\Collection $cTimesheetUser, bool $hasOthers): string {

		$h = '';

		foreach($cTimesheetUser as $eTimesheet) {
			$h .= '<th class="text-end">'.\user\UserUi::getVignette($eTimesheet['user'], '2rem').'</th>';
		}

		if($hasOthers) {
			$h .= '<th class="text-end">'.s("Autres").'</th>';
		}

		return $h;

	}

	public function getPeriodWeekChart(\Collection $cWorkingTimeWeek, int $yearNow, \Collection $cWorkingTimeWeekBefore, int $yearBefore): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		$weeks = ($cWorkingTimeWeek->offsetExists(53) or $cWorkingTimeWeekBefore->offsetExists(53)) ? 53 : 52;

		[$timesNow, $labelsNow] = $this->extractWeekChartValues($cWorkingTimeWeek, $weeks);
		[$timesBefore] = $this->extractWeekChartValues($cWorkingTimeWeekBefore, $weeks);

		$h = '<div class="analyze-bar">';
			$h .= '<canvas '.attr('onrender', 'UtilChart.createDoubleBar(this, "'.s("Temps de travail {value}", $yearNow).'", '.json_encode($timesNow).', "'.s("Temps de travail {value}", $yearBefore).'", '.json_encode($timesBefore).', '.json_encode($labelsNow).', "h")').'</canvas>';
		$h .= '</div>';

		return $h;

	}

	protected function extractWeekChartValues(\Collection $cWorkingTimeWeek, int $weeks): array {

		$times = [];
		$labels = [];

		for($week = 1; $week <= $weeks; $week++) {

			if($cWorkingTimeWeek->offsetExists($week)) {

				$eWorkingTimeWeek = $cWorkingTimeWeek[$week];

				$times[] = round($eWorkingTimeWeek['timeTotal'], 2);

			} else {
				$times[] = 0;
			}

			$labels[] = $week;

		}

		return [$times, $labels];

	}

	public function getPeriodMonthChart(\Collection $cWorkingTimeMonth, int $yearNow, \Collection $cWorkingTimeMonthBefore, int $yearBefore): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		[$timesNow, $labelsNow] = $this->extractMonthChartValues($cWorkingTimeMonth);
		[$timesBefore] = $this->extractMonthChartValues($cWorkingTimeMonthBefore);

		$h = '<div class="analyze-bar">';
			$h .= '<canvas '.attr('onrender', 'UtilChart.createDoubleBar(this, "'.s("Temps de travail {value}", $yearNow).'", '.json_encode($timesNow).', "'.s("Temps de travail {value}", $yearBefore).'", '.json_encode($timesBefore).', '.json_encode($labelsNow).', "h")').'</canvas>';
		$h .= '</div>';

		return $h;

	}

	protected function extractMonthChartValues(\Collection $cWorkingTimeMonth): array {

		$times = [];
		$labels = [];

		for($month = 1; $month <= 12; $month++) {

			if($cWorkingTimeMonth->offsetExists($month)) {

				$eWorkingTimeMonth = $cWorkingTimeMonth[$month];

				$times[] = round($eWorkingTimeMonth['timeTotal'], 2);

			} else {
				$times[] = 0;
			}

			$labels[] = \util\DateUi::getMonthName($month, type: 'short');

		}

		return [$times, $labels];

	}

	public function getWorkingTime(\structure\Structure $eStructure, int $year, ?int $month, ?string $week, \Collection $ccWorkingTimeMonthly, array $workingTimeWeekly, \Collection $ccTimesheetAction, \Collection $ccTimesheetCategory): string {

		if($ccWorkingTimeMonthly->empty()) {
			$h = \main\DesignUi::getEmpty(s("Le suivi du temps de travail en équipe sera disponible lorsque vous aurez renseigné du temps de travail réel cette année."));
			return $h;
		}

		$tabs = '';

		if($month === NULL and $week === NULL) {
			$tabs .= \main\DesignUi::getTabItem('analyze-month', s("Par mois"), TRUE);
			$tabs .= \main\DesignUi::getTabItem('analyze-week', s("Par semaine"));
		}

		$tabs .= \main\DesignUi::getTabItem('analyze-action', s("Par intervention"));
		$tabs .= \main\DesignUi::getTabItem('analyze-category', s("Par catégorie"));

		$panels = '';

			foreach($ccWorkingTimeMonthly as $cWorkingTimeMonthly) {

				$globalTime = $cWorkingTimeMonthly->sum('timeTotal');
				$eUser = $cWorkingTimeMonthly->first()['user'];

				$cTimesheetAction = $ccTimesheetAction[$eUser['id']] ??  new \Collection();
				$cTimesheetCategory = $ccTimesheetCategory[$eUser['id']] ??  new \Collection();

				$this->addDeadTime($cTimesheetAction, $globalTime, [
					'action' => new \work\Action([
						'id' => NULL,
						'color' => '#eee',
						'name' => s("Temps mort")
					]),
					'category' => new \work\Category()
				]);

				$this->addDeadTime($cTimesheetCategory, $globalTime, [
					'category' => new \work\Category([
						'id' => NULL,
						'name' => s("Temps mort")
					])
				]);

				$panels .= '<div class="analyze-working-time-wrapper">';

					$panels .= '<div class="analyze-working-time-user">';

						$panels .= '<h4>'.\user\UserUi::getPerson($eUser, '2rem').'</h4>';

						$panels .= '<div class="analyze-working-time-value">'.\series\TaskUi::convertTime($globalTime).'</div>';

					$panels .= '</div>';

						$panels .= '<div class="tab-panel selected" data-tab="analyze-month">';
							$panels .= '<div class="analyze-working-time-months">';
								for($month = 1; $month <= 12; $month++) {

									$time = $cWorkingTimeMonthly[$year.'-'.sprintf('%02d', $month)]['timeTotal'] ?? 0;

									$panels .= '<div class="analyze-working-time-month">';
										$panels .= '<div class="analyze-working-time-month-name">'.\util\DateUi::getMonthName($month, type: 'short').'</div>';
										$panels .= ($time > 0) ? \series\TaskUi::convertTime($time) : $this->getMonthNone($year, $month);
									$panels .= '</div>';

								}
							$panels .= '</div>';
						$panels .= '</div>';

						$panels .= '<div class="tab-panel" data-tab="analyze-week">';
							$panels .= '<div class="analyze-working-time-weeks">';

								foreach([10 => "😍", 40 => "🙂", 50 => "🙁", 51 => "🤬"] as $hours => $icon) {

									$weeks = $workingTimeWeekly[$eUser['id']][$hours] ?? 0;

									if($hours === 10) {
										$weeks += $workingTimeWeekly[$eUser['id']][0] ?? 0;
									}

									$panels .= '<div class="analyze-working-time-week text-end">';
										$panels .= '<span class="analyze-working-time-week-name">';
											$panels .= match($hours) {
												10 => s("< {value}", TaskUi::convertTime(10, FALSE)),
												40 => s("{from} à {to}", ['from' => TaskUi::convertTime(11, FALSE), 'to' => TaskUi::convertTime(39, FALSE)]),
												50 => s("{from} à {to}", ['from' => TaskUi::convertTime(40, FALSE), 'to' => TaskUi::convertTime(49, FALSE)]),
												51 => s("> {value}", TaskUi::convertTime(50, FALSE))
											};
											$panels .= '<span class="analyze-working-time-icon">'.$icon.'</span>';
										$panels .= '</span> ';
									$panels .= '</div>';
									$panels .= '<div class="analyze-working-time-week">';
										$panels .= p("{value} semaine", "{value} semaines", $weeks);
									$panels .= '</div>';

								}
							$panels .= '</div>';
						$panels .= '</div>';

					$panels .= '</div>';

					$panels .= '<div class="tab-panel" data-tab="analyze-action">';
						$panels .= '<div class="analyze-working-time-actions analyze-chart-table">';
							$panels .= $this->getActionTimesheetTable($eStructure, $year, $eUser, $cTimesheetAction);
							$panels .= $this->getActionPie($cTimesheetAction);
						$panels .= '</div>';
					$panels .= '</div>';

					$panels .= '<div class="tab-panel" data-tab="analyze-category">';
						$panels .= '<div class="analyze-working-time-categories analyze-chart-table">';
							$panels .= $this->getCategoryTimesheetTable($eStructure, $year, $eUser, $cTimesheetCategory);
							$panels .= $this->getCategoryPie($cTimesheetCategory);
						$panels .= '</div>';
					$panels .= '</div>';


			}

		return \main\DesignUi::getPageTabs($tabs, panels: $panels, attributes: [
			'id' => 'series-analyze-team',
			'onrender' => 'Lime.Tab.restore(this, "analyze-month")'
		]);

	}

	public function getPace(\structure\Structure $eStructure, array $years, int $year, \Collection $cAction, \work\Action $eActionPace, \Collection $cPlant, \Collection $cPlantCompare, ?int $yearCompare): string {

		if($cPlant->empty()) {
			return $this->getPaceEmpty($year, $cAction);
		}

		$h = '';

		if($year >= \Clock::year()) {

			$h .= \main\DesignUi::getCallout('info', s("Pour les cultures en cours, ces chiffres changent à chaque nouveau temps de travail saisi."));

		}

		$compare = '';

		if(count($years) > 1) {

			$url = \structure\StructureUi::urlAnalyzeWorkingTime($eStructure, $year, \structure\Member::PACE);

			// L'intervention lue au téléphone reste choisie
			if($eActionPace->notEmpty()) {
				$url = \util\HttpUi::setArgument($url, 'action', (string)$eActionPace['id']);
			}

			$compare .= '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">'.s("Comparer").'</a>';
			$compare .= ' <div class="dropdown-list">';
				foreach($years as $selectedYear) {
					if($year !== $selectedYear) {
						$compare .= '<a '.attr('href', \util\HttpUi::setArgument($url, 'compare', (string)$selectedYear)).' class="dropdown-item'.($selectedYear === $yearCompare ? ' selected' : '').'">'.s("avec {value}", $selectedYear).'</a>';
					}
				}
				if($cPlantCompare->notEmpty()) {
					$compare .= '<a '.attr('href', $url).' class="dropdown-item">'.s("ne plus comparer").'</a>';
				}
			$compare .= '</div>';
		}

		$h .= \main\DesignUi::getTitle('h2', s("Par heure travaillée"), $compare);

		$h .= $this->getPaceList($eStructure, $year, $cAction, $eActionPace, $cPlant, $cPlantCompare, $yearCompare);

		$h .= '<div id="series-wrapper" class="series-item-wrapper series-item-working-time-wrapper analyze-pace stick-md hide-sm-down" style="--analyze-pace-actions: '.$cAction->count().'">';

			$h .= '<div class="series-item-header series-item-header-not-sticky series-item-working-time">';

				$h .= '<div class="util-table-header" style="grid-column: span 2">';
					$h .= s("Espèce");
				$h .= '</div>';
				$h .= '<div class="util-table-header text-end">';
					$h .= s("Surface");
				$h .= '</div>';
				$h .= '<div class="util-table-header series-item-working-time-harvested text-end">';
					$h .= s("Récolté");
				$h .= '</div>';
				foreach($cAction as $eAction) {
					$h .= '<div class="util-table-header text-end color-action" style="--action-color: '.encode($eAction['color']).'">';
						$h .= encode($eAction['name']);
					$h .= '</div>';
				}
			$h .= '</div>';

			$h .= '<div class="series-item-body" style="width: fit-content">';

				foreach($cPlant as $ePlant) {

					$h .= $this->getPaceByPlant($ePlant, $cAction);

					if($cPlantCompare->offsetExists($ePlant['id'])) {
						$h .= $this->getPaceByPlant($cPlantCompare[$ePlant['id']], $cAction, $yearCompare);
					}

				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Au téléphone, une intervention à la fois, choisie au-dessus de la liste, quand le tableau du bureau les met toutes en colonnes :
	 * aucun balisage ne sert les deux. Une espèce récoltée en plusieurs unités a un rang par unité, et celle que l'intervention
	 * n'occupe aucune des deux années n'a pas de rang.
	 */
	protected function getPaceList(\structure\Structure $eStructure, int $year, \Collection $cAction, \work\Action $eActionPace, \Collection $cPlant, \Collection $cPlantCompare, ?int $yearCompare): string {

		$hasCompare = $cPlantCompare->notEmpty();
		$rows = '';

		if($eActionPace->notEmpty()) {

			foreach($cPlant as $ePlant) {
				$rows .= $this->getPaceRows($ePlant, $cPlantCompare[$ePlant['id']] ?? new \plant\Plant(), $eActionPace, $hasCompare);
			}

		}

		// Déclaré dans DuplicateMarkupSentinel
		$h = '<div class="hide-md-up">';

			$h .= $this->getPaceOptions($eStructure, $year, $cAction, $eActionPace, $yearCompare);

			if($rows === '') {
				// Une intervention peut avoir un temps sans productivité, comme une récolte dont la quantité n'est pas saisie
				$h .= $eActionPace->empty() ? $this->getPaceEmpty($year, $cAction) : \main\DesignUi::getEmpty(s("Aucune productivité en {value} pour cette intervention.", $year));
			} else {

				$hasHarvest = ($eActionPace['pace'] === \work\Action::BY_HARVEST);

				$h .= '<table class="util-table-stack util-list-cards util-table-compare'.($hasCompare ? ' util-table-compare-years' : '').'">';
					$h .= '<thead>';
						if($hasCompare) {
							$h .= \main\DesignUi::getCompareHead(
								s("Espèce"),
								s("{action} par heure {year}", ['action' => encode($eActionPace['name']), 'year' => $year]),
								$hasHarvest ? s("Surface, récolté {value}", $year) : s("Surface {value}", $year),
								(string)$yearCompare
							);
						} else {
							$h .= \main\DesignUi::getCompareHead(
								s("Espèce"),
								s("{value} par heure", encode($eActionPace['name'])),
								$hasHarvest ? s("Surface, récolté") : s("Surface")
							);
						}
					$h .= '</thead>';
					$h .= '<tbody>'.$rows.'</tbody>';
				$h .= '</table>';

			}

		$h .= '</div>';

		return $h;

	}

	protected function getPaceOptions(\structure\Structure $eStructure, int $year, \Collection $cAction, \work\Action $eActionPace, ?int $yearCompare): string {

		$url = \structure\StructureUi::urlAnalyzeWorkingTime($eStructure, $year, \structure\Member::PACE).'?'.($yearCompare === NULL ? '' : 'compare='.$yearCompare.'&').'action=';

		$options = '';

		foreach($cAction as $eAction) {
			$options .= \main\DesignUi::getFilterOption(encode($eAction['name']), ['href' => $url.$eAction['id'], 'data-ajax-keep-scroll' => ''], $eAction->is($eActionPace));
		}

		return \main\DesignUi::getFilterOptions($options, 'mb-1', fold: [s("1 autre intervention"), s("{value} autres interventions", ['value' => '{value}'])]);

	}

	protected function getPaceRows(\plant\Plant $ePlant, \plant\Plant $ePlantCompare, \work\Action $eAction, bool $hasCompare): string {

		$paces = $this->getPacesByPlant($ePlant, $eAction);
		$pacesCompare = $ePlantCompare->empty() ? [] : $this->getPacesByPlant($ePlantCompare, $eAction);

		if($paces === [] and $pacesCompare === []) {
			return '';
		}

		$getValue = fn(string $unit, ?float $pace) => ($pace === NULL) ? \util\TextUi::none() : new SeriesUi()->getPaceValue($eAction, $pace, $unit);

		$cTaskHarvested = ($eAction['pace'] === \work\Action::BY_HARVEST) ? $ePlant['cTaskHarvested'] : new \Collection();

		// Une unité récoltée sans temps saisi, ou la seule année d'avant, garde son rang, avec le tiret à la place de ce qui lui manque
		$units = array_keys($paces + $cTaskHarvested->getArrayCopy() + $pacesCompare);

		$h = '';

		foreach($units as $position => $unit) {

			$details = [];

			if($position === 0) {
				$details[] = s("{value} m²", \util\TextUi::number($ePlant['area']));
			}

			if($cTaskHarvested->offsetExists($unit)) {
				$details[] = \product\UnitUi::getValue(round($cTaskHarvested[$unit]['totalHarvested']), $unit, TRUE);
			}

			$h .= '<tr class="util-table-stack-lead'.($position === 0 ? '' : ' util-table-compare-more').'">';
				$h .= '<td class="td-min-content">'.($position === 0 ? \plant\PlantUi::getVignette($ePlant, '2rem') : '').'</td>';
				$h .= '<td>';
					$h .= '<span class="util-list-subject">'.($position === 0 ? encode($ePlant['name']) : '').'</span>';
					$h .= '<div class="util-annotation">'.implode(' · ', $details).'</div>';
				$h .= '</td>';
				$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.$getValue($unit, $paces[$unit] ?? NULL).'</td>';
				if($hasCompare) {
					$h .= '<td class="util-table-compare-before">'.\main\DesignUi::getVariationPercent($paces[$unit] ?? NULL, $pacesCompare[$unit] ?? NULL).' '.$getValue($unit, $pacesCompare[$unit] ?? NULL).'</td>';
				}
			$h .= '</tr>';

		}

		return $h;

	}

	private function getPacesByPlant(\plant\Plant $ePlant, \work\Action $eAction): array {

		if($ePlant['cTask']->offsetExists($eAction['id']) === FALSE) {
			return [];
		}

		$eTask = $ePlant['cTask'][$eAction['id']];

		return ($eTask['totalTime'] > 0) ? $eAction->getPaces($eTask['area'], $eTask['plants'], $eTask['totalTime'], $ePlant['cTaskHarvested']) : [];

	}

	protected function getPaceEmpty(int $year, \Collection $cAction): string {
		return \main\DesignUi::getEmpty(s("Aucun temps de travail saisi en {year} sur les actions dont la productivité est suivie : {value}.", ['year' => $year, 'value' => implode(', ', array_map(encode(...), $cAction->getColumn('name')))]));
	}

	protected function getPaceByPlant(\plant\Plant $ePlant, \Collection $cAction, ?int $yearCompare = NULL): string {

		$area = $ePlant['area'];
		$cTask = $ePlant['cTask'];
		$cTaskHarvested = $ePlant['cTaskHarvested'];

		$h = '<div class="series-item series-item-working-time '.($yearCompare ? 'series-item-compare' : '').'">';
			$h .= '<div>';
				if($yearCompare === NULL) {
					$h .= \plant\PlantUi::getVignette($ePlant, '2rem');
				}
			$h .= '</div>';
			$h .= '<div>';
				if($yearCompare === NULL) {
					$h .= encode($ePlant['name']);
				} else {
					$h .= '<div class="text-end"><i>('.$yearCompare.')</i></div>';
				}
			$h .= '</div>';
			$h .= '<div class="text-end">';
				$h .= s("{value} m²", \util\TextUi::number($area));
			$h .= '</div>';
			$h .= '<div class="series-item-working-time-harvested text-end">';
				foreach($cTaskHarvested as $eTaskHarvested) {
					$h .= '<div>'.\product\UnitUi::getValue(round($eTaskHarvested['totalHarvested']), $eTaskHarvested['harvestUnit'], TRUE).'</div>';
				}
			$h .= '</div>';

			foreach($cAction as $eAction) {

				$h .= '<div class="text-end color-action" style="--action-color: '.encode($eAction['color']).'">';

					if($cTask->offsetExists($eAction['id'])) {

						$eTask = $cTask[$eAction['id']];

						if($eTask['totalTime'] > 0) {
							$h .= new SeriesUi()->getPace($cTask[$eAction['id']]['area'], $cTask[$eAction['id']]['plants'], $eTask['action'], $eTask['totalTime'], $cTaskHarvested);
						}

					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	protected function getActionTimesheetTable(\structure\Structure $eStructure, int $year, \user\User $eUser, \Collection $cTimesheet): string {

		$globalTime = $cTimesheet->sum('timeTotal');

		$h = '<table class="tr-even analyze-values stick-xs">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Intervention").'</th>';
					$h .= '<th>'.s("Catégorie").'</th>';
					$h .= '<th class="text-center" colspan="2">'.s("Temps passé").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

				$position = 0;

				foreach($cTimesheet as $eTimesheet) {

					if($position++ === 20) {
						break;
					}

					$isLost = ($eTimesheet['action']->notEmpty() and $eTimesheet['action']['id'] === NULL);

					$h .= '<tr class="'.($isLost ? 'analyze-lost' : '').'">';

						$h .= '<td>';
							$h .= encode($eTimesheet['action']['name']);
						$h .= '</td>';
						$h .= '<td class="color-muted">';
							if($eTimesheet['category']->notEmpty()) {
								$h .= encode($eTimesheet['category']['name']);
							}
						$h .= '</td>';
						$h .= '<td class="text-end">';
							$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
						$h .= '</td>';
						$h .= '<td class="util-annotation">';
							if($globalTime > 0) {
								$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $globalTime * 100);
							}
						$h .= '</td>';
						$h .= '<td class="text-end">';
							if(
								$eStructure->canPersonalData() and
								$eTimesheet['action']['id'] !== NULL
							) {
								$h .= '<a href="/series/analyze:tasks?id='.$eStructure['id'].'&action='.$eTimesheet['action']['id'].'&status='.Task::DONE.'&year='.$year.'&category='.$eTimesheet['category']['id'].'&user='.$eUser['id'].'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('calendar3').'</a> ';
							}
						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	protected function getCategoryTimesheetTable(\structure\Structure $eStructure, int $year, \user\User $eUser, \Collection $cTimesheet): string {

		$globalTime = $cTimesheet->sum('timeTotal');

		$h = '<table class="tr-even analyze-values stick-xs">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Catégorie").'</th>';
					$h .= '<th class="text-center" colspan="2">'.s("Temps passé").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

				$position = 0;

				foreach($cTimesheet as $eTimesheet) {

					if($position++ === 15) {
						break;
					}

					$isLost = ($eTimesheet['category']->notEmpty() and $eTimesheet['category']['id'] === NULL);

					$h .= '<tr class="'.($isLost ? 'analyze-lost' : '').'">';

						$h .= '<td>';
							$h .= encode($eTimesheet['category']['name']);
						$h .= '</td>';
						$h .= '<td class="text-end">';
							$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
						$h .= '</td>';
						$h .= '<td class="util-annotation">';
							if($globalTime > 0) {
								$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $globalTime * 100);
							}
						$h .= '</td>';
						$h .= '<td class="text-end">';
							if(
								$eStructure->canPersonalData() and
								$eTimesheet['category']['id'] !== NULL
							) {
								$h .= '<a href="/series/analyze:tasks?id='.$eStructure['id'].'&category='.$eTimesheet['category']['id'].'&status='.Task::DONE.'&year='.$year.'&category='.$eTimesheet['category']['id'].'&user='.$eUser['id'].'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('calendar3').'</a> ';
							}
						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	public function getPlantTime(\plant\Plant $ePlant, int $year, \Collection $cPlantTimesheet, \Collection $cTimesheetByAction, \Collection $cTimesheetByUser, \Collection $cPlantMonth, \Collection $cPlantMonthBefore, \Collection $cPlantWeek, \Collection $cPlantWeekBefore): \Panel {

		$h = '';

		if($cPlantTimesheet->notEmpty()) {

			$h .= $this->getPlantTimesheet($ePlant, $cPlantTimesheet, $year);

			if($cTimesheetByAction->notEmpty()) {

				$h .= '<h3>'.s("Temps de travail par intervention").'</h3>';
				$h .= '<div class="analyze-chart-table">';
					$h .= $this->getActionPie($cTimesheetByAction);
					$h .= $this->getPlantActionsTable($ePlant, $year, $cTimesheetByAction, $cTimesheetByUser);
				$h .= '</div>';

				$h .= '<br/>';

				$h .= '<h3>'.s("Temps de travail mensuel").'</h3>';
				$h .= '<div class="analyze-chart-table">';
					$h .= $this->getPeriodMonthTable($cPlantMonth, year: $year);
					$h .= $this->getPeriodMonthChart($cPlantMonth, $year, $cPlantMonthBefore, $year - 1);
				$h .= '</div>';

				$h .= '<br/>';

				$h .= '<h3>'.s("Temps de travail hebdomadaire").'</h3>';
				$h .= $this->getPeriodWeekChart($cPlantWeek, $year, $cPlantWeekBefore, $year - 1);

			} else {
				$h .= \main\DesignUi::getEmpty(s("Aucune intervention pour cette espèce en {value}.", $year));
			}

		} else {

			$h .= \main\DesignUi::getEmpty(s("Aucun temps de travail saisi sur une série de cette espèce."));

		}

		$title = s("{value} en {year}", ['value' => encode($ePlant['name']), 'year' => $year]);

		return new \Panel(
			id: 'panel-plant-analyze',
			documentTitle: $title,
			body: $h,
			header: \main\DesignUi::getVignette('h2', \plant\PlantUi::getVignette($ePlant, '3rem'), '<span>'.$title.'</span>', 'panel-title'),
		);

	}

	public function getPlantTimesheet(\plant\Plant $ePlant, \Collection $cPlantTimesheet, ?int $year): string {

		// Une seule tuile, déjà affichée, ne mène nulle part
		if($cPlantTimesheet->count() === 1 and $cPlantTimesheet->first()['year'] === $year) {
			return '';
		}

		$tiles = [];

		foreach($cPlantTimesheet as $ePlantTimesheet) {

			$tiles[] = \main\DesignUi::getFigure(
				TaskUi::convertTime($ePlantTimesheet['timeTotal']),
				(string)$ePlantTimesheet['year'],
				tone: ($ePlantTimesheet['year'] === $year) ? 'selected' : '',
				labelTop: TRUE,
				attributes: ['data-ajax' => '/plant/plant:analyzeTime?structure='.\structure\Structure::getConnected()['id'].'&id='.$ePlant['id'].'&year='.$ePlantTimesheet['year'], 'data-ajax-method' => 'get']
			);

		}

		return \main\DesignUi::getFigures($tiles, layout: 'overflow');

	}

	public function getActionPie($cTimesheetByAction): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition par intervention"),
			$cTimesheetByAction,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['action']['name'],
			fn($eTimesheet) => $eTimesheet['action']['color']
		);

	}

	protected function getPlantActionsTable(\plant\Plant $ePlant, int $year, \Collection $cTimesheetByAction, \Collection $cTimesheetByUser): string {

		$timesheetGlobalTime = $cTimesheetByAction->sum('timeTotal');

		$displayUsers = $ePlant['structure']->canPersonalData();
		$maxColumns = 4;
		$userColumns = ($cTimesheetByUser->count() > $maxColumns) ? $maxColumns - 1 : $cTimesheetByUser->count();
		$cTimesheetByUserSlice = $cTimesheetByUser->slice(0, $userColumns);

		$people = $displayUsers ? $this->getPeopleHead($cTimesheetByUserSlice, $cTimesheetByUser->count() > $maxColumns) : '';

		$h = '<div class="analyze-values'.($people === '' ? ' stick-xs' : '').'">';

			$h .= '<table class="'.($people !== '' ? 'util-table-stack util-list-cards util-table-stack-equal util-table-stack-equal-head' : 'tr-even').'">';

				$h .= '<thead>';
					if($people !== '') {
						$h .= '<tr class="util-table-stack-head util-table-stack-card-only">'.$people.'</tr>';
					}
					$h .= '<tr>';
						$h .= '<th>'.s("Intervention").'</th>';
						$h .= '<th class="text-center analyze-share-head" colspan="2">'.s("Temps passé").'</th>';
						$h .= $people;
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';
					foreach($cTimesheetByAction as $eTimesheet) {

						$h .= '<tr>';

							$h .= '<td class="util-list-subject">';
								$h .= encode($eTimesheet['action']['name']);
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
							$h .= '</td>';
							$h .= '<td class="util-annotation hide-sm-down">';
								$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $timesheetGlobalTime * 100, 0);
							$h .= '</td>';

							if($displayUsers) {

								$cTimesheet = $eTimesheet['cTimesheetUser'];
								$totalTime = 0;

								foreach($cTimesheetByUserSlice as $eTimesheetSlice) {

									$user = $eTimesheetSlice['user']['id'];

									if($cTimesheet->offsetExists($user)) {

										$time = $cTimesheet[$user]['timeTotal'];

										$h .= '<td class="text-end" data-label="'.$eTimesheetSlice['user']->getName().'">';
											$h .= TaskUi::convertTime($time);
										$h .= '</td>';

										$totalTime += $time;

									} else {
										// La colonne est celle d'un utilisateur qui a du temps sur la plante : sans ligne pour cette action, il y a passé 0 h
										$h .= '<td class="text-end" data-label="'.$eTimesheetSlice['user']->getName().'">'.TaskUi::convertTime(0.0).'</td>';
									}

								}

								if($cTimesheetByUser->count() > $maxColumns) {

									$remainingTime = $eTimesheet['timeTotal'] - $totalTime;

									$h .= '<td class="text-end" data-label="'.s("Autres").'">';
										$h .= TaskUi::convertTime($remainingTime);
									$h .= '</td>';

								}

							}

						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold">';

						$h .= '<td class="util-list-subject">';
							$h .= s("Total");
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= TaskUi::convertTime($timesheetGlobalTime);
						$h .= '</td>';
						$h .= '<td class="hide-sm-down"></td>';

						if($displayUsers) {

							foreach($cTimesheetByUserSlice as $eTimesheet) {
								$h .= '<td class="text-end" data-label="'.$eTimesheet['user']->getName().'">'.TaskUi::convertTime($eTimesheet['timeTotal']).'</td>';
							}

							if($cTimesheetByUser->count() > $maxColumns) {
								$remainingTime = $timesheetGlobalTime - $cTimesheetByUserSlice->sum('timeTotal');
								$h .= '<td class="text-end" data-label="'.s("Autres").'">'.TaskUi::convertTime($remainingTime).'</td>';
							}

						}

					$h .= '</tr>';
				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public function getBestActions(
		\structure\Structure $eStructure, int $year, ?int $month, ?string $week, ?float $globalTime,
		\Collection $cTimesheetAction, \Collection $cccTimesheetActionMonthly,
		\Collection $cTimesheetCategory, \Collection $ccTimesheetCategoryMonthly,
		\Collection $cTimesheetPlant, \Collection $ccTimesheetPlantMonthly,
		\Collection $cTimesheetSeries,
		\Collection $ccTimesheetSeriesMonthly,
		bool $monthly
	): string {

		if(
			$cTimesheetPlant->empty() and
			$cTimesheetSeries->empty() and
			$cTimesheetAction->empty()
		) {
			$h = \main\DesignUi::getEmpty(s("L'analyse du temps de travail sera disponible lorsque vous aurez saisi du temps de travail cette année."));
			return $h;
		}

		if($globalTime !== NULL) {

			$this->addDeadTime($cTimesheetCategory, $globalTime, [
				'category' => new \work\Category([
					'id' => NULL,
					'name' => s("Temps mort")
				])
			]);

		}

		$tabs = \main\DesignUi::getTabItem('analyze-plant', s("Par espèce"), TRUE);
		$tabs .= \main\DesignUi::getTabItem('analyze-task', s("Par intervention"));
		$tabs .= \main\DesignUi::getTabItem('analyze-category', s("Par catégorie"));
		$tabs .= \main\DesignUi::getTabItem('analyze-series', s("Par série"));

		$panels = '';

			$panels .= '<div class="tab-panel selected" data-tab="analyze-category">';
				$panels .= '<div class="'.($monthly ? '' : 'analyze-chart-table').'">';
					if($monthly === FALSE) {
						$panels .= $this->getCategoryPie($cTimesheetCategory);
					}
					$panels .= $this->getCategoryTable($eStructure, $year, $month, $week, $globalTime, $cTimesheetCategory, $ccTimesheetCategoryMonthly, $monthly);
				$panels .= '</div>';
			$panels .= '</div>';

			$panels .= '<div class="tab-panel" data-tab="analyze-plant">';
				if($cTimesheetPlant->empty()) {
					$panels .= '<div class="util-block util-block-empty">';
						$panels .= s("Vous n'avez pas encore travaillé sur des espèces cette année.");
					$panels .= '</div>';
				} else {
					$panels .= '<div class="'.($monthly ? '' : 'analyze-chart-table').'">';
						if($monthly === FALSE) {
							$panels .= $this->getPlantPie($cTimesheetPlant);
						}
						$panels .= $this->getPlantTable($eStructure, $year, $month, $week, $cTimesheetPlant, $ccTimesheetPlantMonthly, $monthly);
					$panels .= '</div>';
				}
			$panels .= '</div>';

			$panels .= '<div class="tab-panel" data-tab="analyze-series">';
				if($cTimesheetPlant->empty()) {
					$panels .= '<div class="util-block util-block-empty">';
						$panels .= s("Vous n'avez pas encore travaillé sur des séries cette année.");
					$panels .= '</div>';
				} else {
					$panels .= '<div class="analyze-chart-table">';
						$panels .= $this->getSeriesPie($cTimesheetSeries);
						$panels .= $this->getSeriesTable($cTimesheetSeries);
					$panels .= '</div>';
					if($ccTimesheetSeriesMonthly->notEmpty()) {
						$panels .= '<h2>'.s("Évolution mensuelle").'</h2>';
						$panels .= $this->getSeriesMonthly($ccTimesheetSeriesMonthly);
					}
				}
			$panels .= '</div>';

			$panels .= '<div class="tab-panel" data-tab="analyze-task">';
				$panels .= '<div class="'.($monthly ? '' : 'analyze-chart-table').'">';
					if($monthly === FALSE) {
						$panels .= $this->getBestActionsPie($cTimesheetAction);
					}
					$panels .= $this->getBestActionsTable($eStructure, $year, $month, $week, $cTimesheetAction, $cccTimesheetActionMonthly, $monthly);
				$panels .= '</div>';
			$panels .= '</div>';

		return \main\DesignUi::getPageTabs($tabs, panels: $panels, attributes: [
			'id' => 'series-analyze-working-time',
			'onrender' => 'Lime.Tab.restore(this, "analyze-plant")'
		]);

	}

	protected function addDeadTime(\Collection $cTimesheet, float $globalTime, array $properties): void {

		$timesheetGlobalTime = $cTimesheet->sum('timeTotal');

		$difference = round($globalTime - $timesheetGlobalTime, 2);

		if($difference > 0) {

			$cTimesheet[] = new Timesheet($properties + [
				'timeTotal' => $difference
			]);

			$cTimesheet->sort(['timeTotal' => SORT_DESC]);

		}

	}

	/**
	 * Les gestes d'un rang de temps, dans l'ordre où l'écran les montre. `$filter` borne la liste des interventions au rang,
	 * `$analyze` est l'adresse du détail de son temps, qui se lit sur une année et jamais sur un mois ni sur une semaine.
	 */
	protected function getTimeLinks(\structure\Structure $eStructure, int $year, ?int $month, ?string $week, string $filter, string $analyze): array {

		$links = [];

		if($eStructure->canPersonalData()) {
			$links[] = [
				'url' => '/series/analyze:tasks?id='.$eStructure['id'].'&status='.Task::DONE.$filter.'&year='.$year.($month ? '&month='.$month : '').($week ? '&week='.encode($week) : ''),
				'icon' => 'calendar3',
				'label' => s("Voir les interventions"),
			];
		}

		if($month === NULL and $week === NULL) {
			$links[] = [
				'url' => $analyze.'&year='.$year,
				'icon' => 'search',
				'label' => s("Voir le détail du temps"),
			];
		}

		return $links;

	}

	/**
	 * Dans la table, un bouton par geste. Dans la carte du téléphone, le rang entier les porte : il ouvre un menu quand il en
	 * a deux et mène droit au seul qu'il ait. Seul le premier porte util-table-row-open, que le menu demande et qui
	 * empêcherait le lien du second de couvrir son rang. Un rang sans geste garde la place du chevron, pour que tous les
	 * temps s'alignent. La vue par mois reste une table à toutes les largeurs.
	 */
	protected function getTimeActions(string $name, array $links, bool $monthly = FALSE): string {

		$buttons = '';
		$items = '';

		foreach($links as ['url' => $url, 'icon' => $icon, 'label' => $label]) {
			$buttons .= '<a href="'.$url.'" class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon($icon).'</a> ';
			$items .= '<a href="'.$url.'" class="dropdown-item">'.$label.'</a>';
		}

		if($monthly) {
			return $buttons;
		}

		$chevron = \Asset::icon('chevron-right');

		$card = match(count($links)) {
			0 => '<span class="not-visible">'.$chevron.'</span>',
			1 => '<a href="'.first($links)['url'].'" class="util-link-cover">'.$chevron.'</a>',
			2 => \main\DesignUi::getGear($items, $name, rowMenu: TRUE)
		};

		return '<div class="util-table-stack-table-only">'.$buttons.'</div><div class="util-table-stack-card-only">'.$card.'</div>';

	}

	public function getCategoryPie(\Collection $cTimesheet): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition par catégorie"),
			$cTimesheet,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['category']['name']
		);

	}

	protected function getCategoryTable(\structure\Structure $eStructure, int $year, ?int $month, ?string $week, ?float $globalTime, \Collection $cTimesheet, \Collection $ccTimesheetMonthly, bool $monthly): string {

		$search = new \Search()
			->sort(GET('sort'))
			->validateSort(['category', 'time'], 'time-');

		$cTimesheet->sort($search->buildSort([
			'category' => fn($direction) => [
				'category' => ['name' => $direction]
			],
			'time' => fn($direction) => [
				'timeTotal' => $direction
			]
		]));

		$globalTime ??= $cTimesheet->sum('timeTotal');

		$h = '<div class="'.($monthly ? 'util-overflow-lg stick-xs' : '').'">';

			$h .= '<table class="analyze-values '.($monthly ? 'tr-even analyze-month-table-5' : 'util-table-stack util-list-cards util-table-stack-bands analyze-times').'">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.$search->linkSort('category', s("Catégorie")).'</th>';
						$h .= '<th class="text-end">'.$search->linkSort('time', s("Temps passé"), SORT_DESC).'</th>';
						$h .= '<th>';
							$h .= new \main\ChartUi()->getMonthlyLink($monthly ? 'time' : NULL, 'time');
						$h .= '</th>';

						if($monthly) {
							for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {
								$h .= '<th class="text-center">'.\util\DateUi::getMonthName($monthlyMonth, type: 'short').'</th>';
							}
						}

						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					foreach($cTimesheet as $eTimesheet) {

						$eCategory = $eTimesheet['category'];
						$isLost = ($eCategory['id'] === NULL);
						$links = $isLost ? [] : $this->getTimeLinks($eStructure, $year, $month, $week, '&category='.$eCategory['id'], '/work/action:analyzeTime?structure='.$eStructure['id'].'&category='.$eCategory['id']);

						$h .= '<tr class="analyze-times-row'.($isLost ? ' analyze-lost' : '').(($monthly === FALSE and count($links) > 1) ? ' util-table-row-open' : '').'">';

							$h .= '<td class="util-list-subject">';
								$h .= encode($eCategory['name']);
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
							$h .= '</td>';
							$h .= '<td class="util-annotation util-table-stack-table-only">';
								if($globalTime > 0) {
									$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $globalTime * 100);
								}
							$h .= '</td>';

							if($monthly) {

								if($isLost) {

									// Le temps mort n'a pas de catégorie et la vue ne le calcule pas par mois. Sa ligne entièrement vide prend la bande
									// de l'analyse des ventes plutôt que douze tirets, et la colonne des gestes, sans élément à ouvrir, reste vide
									$h .= '<td class="analyze-month-value analyze-empty" colspan="12"></td>';

								} else {

									for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {

										$eTimesheetMonthly = $ccTimesheetMonthly[$eCategory['id']][$monthlyMonth] ?? new Timesheet();

										$h .= $this->getMonthCell($eTimesheetMonthly, $year, $monthlyMonth);

									}

								}

							}

							$h .= '<td class="text-end util-table-stack-action">'.$this->getTimeActions(encode($eCategory['name']), $links, $monthly).'</td>';

						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold">';

						$h .= '<td class="util-list-subject">';
							$h .= s("Total");
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= TaskUi::convertTime($globalTime);
						$h .= '</td>';
						$h .= '<td colspan="'.($monthly ? 2 + 12 : 2).'" class="util-table-stack-action">';
							$h .= $this->getTimeActions('', [], $monthly);
						$h .= '</td>';

					$h .= '</tr>';
				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public function getPlantPie(\Collection $cTimesheet): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition par espèce"),
			$cTimesheet,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['plant']['name']
		);

	}

	/**
	 * La case d'un mois des grilles mensuelles. Un mois sans temps centre son tiret comme l'en-tête de son mois : en fin
	 * de cellule, le tiret se lirait comme le signe du nombre suivant. Un mois à venir reste vide.
	 */
	protected function getMonthCell(Timesheet $eTimesheetMonthly, int $year, int $month): string {

		if($eTimesheetMonthly->empty()) {
			return '<td class="text-center analyze-month-value">'.$this->getMonthNone($year, $month).'</td>';
		}

		return '<td class="text-end analyze-month-value">'.TaskUi::convertTime(max(1, $eTimesheetMonthly['timeTotal']), showMinutes: FALSE).'</td>';

	}

	protected function getPlantTable(\structure\Structure $eStructure, int $year, ?int $month, ?string $week, \Collection $cTimesheet, \Collection $ccTimesheetMonthly, bool $monthly): string {

		$timesheetGlobalTime = (float)$cTimesheet->sum('timeTotal');

		if($timesheetGlobalTime === 0.0) {
			return \main\DesignUi::getCallout('info', s("Aucun temps de travail saisi sur une espèce pendant cette période."));
		}

		$search = new \Search()
			->sort(GET('sort'))
			->validateSort(['plant', 'time'], 'time-');

		$cTimesheet->sort($search->buildSort([
			'plant' => fn($direction) => [
				'plant' => ['name' => $direction]
			],
			'time' => fn($direction) => [
				'timeTotal' => $direction
			]
		]));

		$h = '<div class="analyze-values">';

			$h .= '<div class="'.($monthly ? 'util-overflow-lg stick-xs' : '').'">';

				$h .= '<table class="'.($monthly ? 'tr-even analyze-month-table-5' : 'util-table-stack util-list-cards util-table-stack-bands analyze-times').'">';

					$h .= '<thead>';
						$h .= '<tr>';
							$h .= '<th>'.$search->linkSort('plant', s("Espèce")).'</th>';
							$h .= '<th class="text-end">'.$search->linkSort('time', s("Temps passé"), SORT_DESC).'</th>';
							$h .= '<th>';
								$h .= new \main\ChartUi()->getMonthlyLink($monthly ? 'time' : NULL, 'time');
							$h .= '</th>';

							if($monthly) {
								for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {
									$h .= '<th class="text-center">'.\util\DateUi::getMonthName($monthlyMonth, type: 'short').'</th>';
								}
							} else {
								$h .= '<th class="text-end">'.s("Dont hors série").'</th>';
							}

							$h .= '<th></th>';
						$h .= '</tr>';
					$h .= '</thead>';
					$h .= '<tbody>';

						foreach($cTimesheet as $eTimesheet) {

							$links = $this->getTimeLinks($eStructure, $year, $month, $week, '&plant='.$eTimesheet['plant']['id'], '/plant/plant:analyzeTime?structure='.$eStructure['id'].'&id='.$eTimesheet['plant']['id']);

							$h .= '<tr class="analyze-times-row util-table-stack-lead'.(($monthly === FALSE and count($links) > 1) ? ' util-table-row-open' : '').'">';

								$h .= '<td class="util-list-subject">';
									$h .= \main\DesignUi::getVignette('div', \plant\PlantUi::getVignette($eTimesheet['plant'], '2rem'), '<span class="analyze-times-name">'.encode($eTimesheet['plant']['name']).'</span>');
								$h .= '</td>';
								$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
									$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
								$h .= '</td>';
								$h .= '<td class="util-annotation util-table-stack-table-only">';
									$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $timesheetGlobalTime * 100, 0);
								$h .= '</td>';

								if($monthly) {

									for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {

										$eTimesheetMonthly = $ccTimesheetMonthly[$eTimesheet['plant']['id']][$monthlyMonth] ?? new Timesheet();

										$h .= $this->getMonthCell($eTimesheetMonthly, $year, $monthlyMonth);

									}

								} else {
									// La carte tait un temps nul, qui se répèterait sur presque chaque espèce
									$h .= '<td class="text-end util-table-stack-muted'.($eTimesheet['timeNoSeries'] > 0 ? '' : ' util-table-stack-table-only').'" data-label="'.s("Dont hors série").'">';
										$h .= TaskUi::convertTime($eTimesheet['timeNoSeries']);
									$h .= '</td>';
								}

								$h .= '<td class="text-end td-min-content util-table-stack-action">'.$this->getTimeActions(encode($eTimesheet['plant']['name']), $links, $monthly).'</td>';

							$h .= '</tr>';

						}

						$h .= '<tr class="tr-bold">';

							$h .= '<td class="util-list-subject">';
								$h .= s("Total");
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= TaskUi::convertTime($timesheetGlobalTime);
							$h .= '</td>';
							$h .= '<td colspan="'.($monthly ? 2 + 12 : 3).'" class="util-table-stack-action">';
								$h .= $this->getTimeActions('', [], $monthly);
							$h .= '</td>';

						$h .= '</tr>';

					$h .= '</tbody>';
				$h .= '</table>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	public function getSeriesPie(\Collection $cTimesheet): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition par série"),
			$cTimesheet,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['series']->empty() ? s("Hors série") : $eTimesheet['series']['name']
		);

	}

	public function getSeriesMonthly(\Collection $ccTimesheetMonthly): string {

		return new \main\ChartUi()->buildMonthly(
			$ccTimesheetMonthly,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['hasSeries'] ? s("Dans une série") : s("Hors série")
		);

	}

	protected function getSeriesTable(\Collection $cTimesheet): string {

		$search = new \Search()
			->sort(GET('sort'))
			->validateSort(['series', 'time'], 'time-');

		$cTimesheet->sort($search->buildSort([
			'series' => fn($direction) => [
				'series' => ['name' => $direction]
			],
			'time' => fn($direction) => [
				'timeTotal' => $direction
			]
		]));

		$timesheetGlobalTime = $cTimesheet->sum('timeTotal');

		$h = '<div class="analyze-values">';

			$h .= '<table class="util-table-stack util-list-cards util-table-stack-bands analyze-times">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.$search->linkSort('series', s("Série")).'</th>';
						$h .= '<th class="text-center" colspan="2">'.$search->linkSort('time', s("Temps passé"), SORT_DESC).'</th>';
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					$limit = 20;
					$traits = $this->getSeriesTraits($cTimesheet);

					foreach($cTimesheet as $eTimesheet) {

						$eSeries = $eTimesheet['series'];

						$h .= '<tr class="analyze-times-row">';

							$h .= '<td class="util-list-subject">';
								$h .= $eSeries->empty() ? s("Hors série") : SeriesUi::link($eSeries);
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
							$h .= '</td>';
							// Les cellules de la carte passent avant la part, qui reste au bureau la dernière du rang et en garde le retrait
							$h .= '<td class="util-table-stack-action util-table-stack-card-only">';
								if($eSeries->empty()) {
									$h .= $this->getTimeActions('', []);
								} else {
									$h .= '<a href="'.SeriesUi::url($eSeries).'" class="util-link-cover">'.\Asset::icon('chevron-right').'</a>';
								}
							$h .= '</td>';
							if($eSeries->notEmpty() and isset($traits[$eSeries['id']])) {
								$h .= '<td class="util-annotation util-table-stack-card-only">'.$traits[$eSeries['id']].'</td>';
							}
							$h .= '<td class="util-annotation util-table-stack-table-only">';
								$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $timesheetGlobalTime * 100, 0);
							$h .= '</td>';

						$h .= '</tr>';

						if(--$limit === 0) {
							break;
						}

					}

					$h .= '<tr class="tr-bold">';

						$h .= '<td class="util-list-subject">';
							$h .= s("Total");
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= TaskUi::convertTime($timesheetGlobalTime);
						$h .= '</td>';
						$h .= '<td class="util-table-stack-action">'.$this->getTimeActions('', []).'</td>';

					$h .= '</tr>';
				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui distingue entre elles les séries du même nom d'une liste, par identifiant de série : la saison, puis la surface,
	 * chacune seulement quand elle n'est pas la même pour toutes. Une série seule à porter son nom n'a rien à préciser, et
	 * deux séries que ni l'une ni l'autre ne séparent restent sans repère.
	 */
	protected function getSeriesTraits(\Collection $cTimesheet): array {

		$homonyms = [];

		foreach($cTimesheet as $eTimesheet) {

			$eSeries = $eTimesheet['series'];

			if($eSeries->notEmpty()) {
				$homonyms[$eSeries['name']][$eSeries['id']] = [
					'season' => $eSeries['season'],
					'area' => $eSeries['area'] ?? $eSeries['areaTarget'],
				];
			}

		}

		$traits = [];

		foreach($homonyms as $series) {

			$showSeason = (count(array_unique(array_column($series, 'season'))) > 1);
			$showArea = (count(array_unique(array_column($series, 'area'))) > 1);

			foreach($series as $id => ['season' => $season, 'area' => $area]) {

				$parts = [];

				if($showSeason) {
					$parts[] = s("Saison {value}", $season);
				}

				if($showArea and $area !== NULL) {
					$parts[] = s("{value}&nbsp;m²", $area);
				}

				if($parts !== []) {
					$traits[$id] = implode(' · ', $parts);
				}

			}

		}

		return $traits;

	}

	public function getBestActionsPie(\Collection $cTimesheet): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition du temps de travail"),
			$cTimesheet,
			'timeTotal',
			fn($eTimesheet) => $eTimesheet['action']['name'],
			fn($eTimesheet) => $eTimesheet['action']['color']
		);

	}

	protected function getBestActionsTable(\structure\Structure $eStructure, int $year, ?int $month, ?string $week, \Collection $cTimesheet, \Collection $cccTimesheetMonthly, bool $monthly): string {

		$search = new \Search()
			->sort(GET('sort'))
			->validateSort(['action', 'time'], 'time-');

		$cTimesheet->sort($search->buildSort([
			'action' => fn($direction) => [
				'action' => ['name' => $direction]
			],
			'time' => fn($direction) => [
				'timeTotal' => $direction
			]
		]));

		$timesheetGlobalTime = $cTimesheet->sum('timeTotal');

		// Au téléphone, la catégorie ne se lit que sous un nom que plusieurs catégories se partagent
		$categories = [];

		foreach($cTimesheet as $eTimesheet) {
			$categories[$eTimesheet['action']['name']][$eTimesheet['category']['id']] = TRUE;
		}

		$h = '<div class="'.($monthly ? 'util-overflow-lg stick-xs' : '').'">';

			$h .= '<table class="analyze-values '.($monthly ? 'tr-even analyze-month-table-5' : 'util-table-stack util-list-cards util-table-stack-bands analyze-times').'">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.$search->linkSort('action', s("Intervention")).'</th>';
						if($monthly === FALSE) {
							$h .= '<th>'.s("Catégorie").'</th>';
						}
						$h .= '<th class="text-end">'.$search->linkSort('time', s("Temps passé"), SORT_DESC).'</th>';
						$h .= '<th>';
							$h .= new \main\ChartUi()->getMonthlyLink($monthly ? 'time' : NULL, 'time');
						$h .= '</th>';

						if($monthly) {
							for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {
								$h .= '<th class="text-center">'.\util\DateUi::getMonthName($monthlyMonth, type: 'short').'</th>';
							}
						}

						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					foreach($cTimesheet as $eTimesheet) {

						$filter = '&action='.$eTimesheet['action']['id'].'&category='.$eTimesheet['category']['id'];
						$links = $this->getTimeLinks($eStructure, $year, $month, $week, $filter, '/work/action:analyzeTime?structure='.$eStructure['id'].$filter);

						$h .= '<tr class="analyze-times-row'.(($monthly === FALSE and count($links) > 1) ? ' util-table-row-open' : '').'">';
							$h .= '<td class="util-list-subject">';
								$h .= encode($eTimesheet['action']['name']);
								if($monthly) {
									$h .= '<div class="color-muted" style="line-height: 1"> ';
										$h .= '<small>'.encode($eTimesheet['category']['name']).'</small>';
									$h .= '</div>';
								}
							$h .= '</td>';
							if($monthly === FALSE) {
								$h .= '<td class="color-muted'.(count($categories[$eTimesheet['action']['name']]) > 1 ? '' : ' util-table-stack-table-only').'">';
									$h .= encode($eTimesheet['category']['name']);
								$h .= '</td>';
							}
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= TaskUi::convertTime($eTimesheet['timeTotal']);
							$h .= '</td>';
							$h .= '<td class="util-annotation util-table-stack-table-only">';
								$h .= \util\TextUi::pc($eTimesheet['timeTotal'] / $timesheetGlobalTime * 100, 0);
							$h .= '</td>';

							if($monthly) {

								for($monthlyMonth = 1; $monthlyMonth <= 12; $monthlyMonth++) {

									$eTimesheetMonthly = $cccTimesheetMonthly[$eTimesheet['action']['id']][$eTimesheet['category']['id']][$monthlyMonth] ?? new Timesheet();

									$h .= $this->getMonthCell($eTimesheetMonthly, $year, $monthlyMonth);

								}

							}

							$h .= '<td class="text-end util-table-stack-action">'.$this->getTimeActions(encode($eTimesheet['action']['name']), $links, $monthly).'</td>';

						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold">';

						$h .= '<td class="util-list-subject">';
							$h .= s("Total");
						$h .= '</td>';
						if($monthly === FALSE) {
							$h .= '<td></td>';
						}
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= TaskUi::convertTime($timesheetGlobalTime);
						$h .= '</td>';
						$h .= '<td colspan="'.($monthly ? 2 + 12 : 2).'" class="util-table-stack-action">';
							$h .= $this->getTimeActions('', [], $monthly);
						$h .= '</td>';

					$h .= '</tr>';

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public function getTasks(\structure\Structure $eStructure, \Collection $cTask, \Collection $cUser, float $pages, int $page, \Search $search): string {

		$uiTask = new TaskUi();

		// Au téléphone, l'année que la recherche nomme en tête ne se réécrit pas sur chaque rang
		$getDate = function(string $date) use($search): string {

			$h = \util\DateUi::numeric($date);

			if($search->get('year')) {
				$h = str_replace('/'.$search->get('year'), '<span class="hide-sm-down">/'.$search->get('year').'</span>', $h);
			}

			return $h;

		};

		$h = '';

		$filters = [];

		if($search->get('action')) {
			$filters[] = s("Intervention : {value}", '<b>'.encode($search->get('action')['name']).'</b>');
		}

		if($search->get('category')) {
			$filters[] = s("Catégorie : {value}", '<b>'.encode($search->get('category')['name']).'</b>');
		}

		if($search->get('status')) {
			$filters[] = s("Statut : {value}", '<b>'.\series\TaskUi::p('status')->values[$search->get('status')].'</b>');
		}

		if($search->get('series')) {
			$filters[] = s("Série : {value}", '<b>'.encode($search->get('series')->empty() ? s("Hors série") : $search->get('series')['name']).'</b>');
		}

		if($search->get('plant')) {
			$filters[] = s("Espèce : {value}", '<b>'.encode($search->get('plant')['name']).'</b>');
		}

		if($search->get('year')) {
			$filters[] = s("Année : {value}", '<b>'.$search->get('year').'</b>');
		}

		if($search->get('month')) {
			$filters[] = s("Mois : {value}", '<b>'.mb_ucfirst(\util\DateUi::getMonthName($search->get('month'))).'</b>');
		}

		if($search->get('week')) {
			$filters[] = s("Semaine : {value}", '<b>'.week_number($search->get('week')).'</b>');
		}

		if($search->get('user')->notEmpty()) {
			$filters[] = s("Utilisateur : {value}", '<b>'.$search->get('user')->getName().'</b>');
		}

		if($filters !== []) {
			$h .= '<div class="util-block mb-1">'.implode(' / ', $filters).'</div>';
		}

		if($cTask->empty()) {
			$h .= \main\DesignUi::getEmpty(s("Aucune intervention ne correspond à cette recherche."));
		} else {

			$h .= '<div>';

				$h .= \util\TextUi::pagination($page, $pages);

				$h .= '<table class="util-table-stack util-list-cards analyze-tasks">';

					$h .= '<thead>';
						$h .= '<tr>';
							$h .= '<th>'.s("Date").'</th>';
							$h .= '<th>'.s("Détail").'</th>';
							$h .= '<th class="analyze-tasks-users">'.s("Utilisateurs").'</th>';
							if($eStructure->conf(\structure\Feature::class)['time']) {
								$h .= '<th>'.s("Temps passé").'</th>';
							}
							$h .= '<th></th>';
						$h .= '</tr>';
					$h .= '</thead>';

					$h .= '<tbody>';
						foreach($cTask as $eTask) {

							foreach($cUser as $eUser) {
								$eUser['time'] = $eTask['times'][$eUser['id']] ?? NULL;
							}

							$date = '';

							switch($eTask['status']) {

								case Task::TODO :
									if($eTask['plannedWeek'] !== NULL) {
										$date .= s("Planifiée s{week}, {year}", ['week' => week_number($eTask['plannedWeek']), 'year' => week_year($eTask['plannedWeek'])]);
									} else {
										$date .= s("À planifier");
									}
									break;

								case Task::DONE :
									if($eTask['timesheetStart'] === NULL) {
										if($eTask['doneDate'] !== NULL) {
											$date .= $getDate($eTask['doneDate']);
										} else {
											$date .= s("s{week}, {year}", ['week' => week_number($eTask['doneWeek']), 'year' => week_year($eTask['doneWeek'])]);
										}
									} else {
										if($eTask['timesheetStart'] === $eTask['timesheetStop']) {
											$date .= $getDate($eTask['timesheetStart']);
										} else {
											$date .= $getDate($eTask['timesheetStart']).' '.\Asset::icon('arrow-right').'&nbsp;'.$getDate($eTask['timesheetStop']);
										}
									}
									break;

							}

							$h .= '<tr id="analyze-task-'.$eTask['id'].'" class="util-table-row-open">';
								$h .= '<td class="util-table-stack-table-only">'.$date.'</td>';
								$h .= '<td class="util-table-stack-parts">';
									$h .= $this->getTaskDetail($eTask, $date, (bool)$search->get('action'));
								$h .= '</td>';
								$h .= '<td class="analyze-tasks-users">';
									$h .= $uiTask->getUsersReadOnly($eTask, $cUser);
								$h .= '</td>';
								if($eStructure->conf(\structure\Feature::class)['time']) {
									$h .= '<td class="analyze-tasks-time">';
										$h .= $uiTask->getTime($eTask);
									$h .= '</td>';
								}
								$h .= '<td class="util-table-stack-action">';
									$h .= $this->getTaskActions($eStructure, $eTask);
								$h .= '</td>';

							$h .= '</tr>';

						}
					$h .= '</tbody>';
				$h .= '</table>';

				$h .= \util\TextUi::pagination($page, $pages);

			$h .= '</div>';


		}

		return $h;

	}

	/**
	 * Le nom d'une intervention, sa série et sa note. La carte du téléphone donne ces deux dernières en une phrase qui commence
	 * par la date. Quand la recherche porte sur une seule intervention, dont elle dit déjà le nom, la date prend la place du nom
	 * et la phrase commence par ce que le nom portait d'autre : l'espèce, ou « PARTAGÉ » pour une intervention commune aux
	 * cultures d'une série, puis la variété, les méthodes et la quantité.
	 *
	 * Ce que la phrase ajoute y est écrit une seconde fois, le CSS ne passant pas un contenu d'une cellule d'un tableau à une
	 * autre, ni un morceau du nom hors du nom.
	 */
	protected function getTaskDetail(Task $eTask, string $date, bool $isSingleAction): string {

		$uiTask = new TaskUi();

		$content = $uiTask->getTaskContent($eTask);

		if($isSingleAction) {

			$content = '<div class="util-table-stack-table-only">'.$content.'</div>';
			$content .= '<div class="analyze-tasks-date util-table-stack-card-only">'.$date.'</div>';

			if($eTask['plant']->notEmpty()) {
				$plant = encode($eTask['plant']['name']);
			} else if($eTask['series']->notEmpty()) {
				$plant = s("PARTAGÉ");
			} else {
				$plant = '';
			}

			$added = [
				'<span class="action-name">'.$plant.'</span>',
				...$uiTask->getTaskSizeVariety($eTask),
				...$eTask['cMethod?']()->makeArray(fn($eMethod) => encode($eMethod['name'])),
				new \sequence\FlowUi()->getMore($eTask),
			];

		} else {
			$added = [$date];
		}

		// Lu sans ses balises : une fertilisation sans apport saisi rend un cadre vide (`FlowUi::getMore()`)
		$added = array_filter($added, fn(string $part) => strip_tags($part) !== '');

		$parts = [
			...array_map(fn(string $part) => '<span class="util-table-stack-card-only">'.$part.'</span>', $added),
			...array_filter([$uiTask->getTaskPlace($eTask), $uiTask->getTaskDescription($eTask)], fn(string $part) => $part !== ''),
		];

		$h = '<div class="analyze-tasks-body util-table-stack-parts">';
			$h .= '<div class="util-list-subject">'.$content.'</div>';
			// L'espace qui précède « · » est insécable : ce signe ne commence jamais une ligne
			$h .= '<div class="analyze-tasks-line">'.implode('<span class="util-table-stack-card-only">&nbsp;· </span>', $parts).'</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Au bureau, la roue mène droit à la modification. Au téléphone, le rang ouvre un menu, dont la page de l'intervention
	 * est la première entrée : le temps y mène, au bureau comme dans la carte.
	 */
	protected function getTaskActions(\structure\Structure $eStructure, Task $eTask): string {

		$items = '<a href="'.\planning\TaskDetailUi::url($eTask).'" class="dropdown-item">'.s("Voir l'intervention").'</a>';

		$h = '';

		if($eTask->canWrite()) {

			$update = 'href="/series/task:update?structure='.$eStructure['id'].'&id='.$eTask['id'].'" data-ajax-origin="analyze"';

			$h .= '<div class="util-table-stack-table-only"><a '.$update.' class="btn btn-only-icon btn-color-primary">'.\Asset::icon('gear-fill').'</a></div>';
			$items .= '<a '.$update.' class="dropdown-item">'.s("Modifier").'</a>';

		}

		$h .= '<div class="util-table-stack-card-only">'.\main\DesignUi::getGear($items, encode($eTask['action']['name']), rowMenu: TRUE).'</div>';

		return $h;

	}

}
?>
