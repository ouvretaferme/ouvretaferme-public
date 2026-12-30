<?php
namespace selling;

class AnalyzeUi {

	const ROW_PRODUCT = 'product';
	const ROW_FAMILY = 'family';
	const ROW_VARIANT = 'variant';

	public function __construct() {

		\Asset::css('main', 'chart.css');
		\Asset::js('main', 'chart.js');

		\Asset::css('selling', 'analyzeVariant.css');
		\Asset::js('selling', 'analyzeVariant.js');

	}

	public function getTurnover(\structure\Structure $eStructure, \Collection $cSaleTurnover, ?int $year, ?string $month, ?string $week): string {

		$figures = [];

		foreach($cSaleTurnover as $eSaleTurnover) {
			$figures[] = \main\DesignUi::getFigure(
				\util\TextUi::money($eSaleTurnover['turnover'], precision: 0),
				(string)$eSaleTurnover['year'],
				\structure\StructureUi::urlAnalyzeSelling($eStructure, $eSaleTurnover['year'], \structure\Member::ITEM).'?'.http_build_query(['week' => $week, 'month' => $month]),
				($eSaleTurnover['year'] === $year) ? 'selected' : '',
				labelTop: TRUE
			);
		}

		return \main\DesignUi::getFigures($figures, layout: 'overflow');
	}

	public function getShopTurnover(\structure\Structure $eStructure, \shop\Shop $eShop, \Collection $cSaleTurnover, ?int $year): string {

		$figures = [];

		foreach($cSaleTurnover as $eSaleTurnover) {
			$figures[] = \main\DesignUi::getFigure(
				\util\TextUi::money($eSaleTurnover['turnover'], precision: 0),
				(string)$eSaleTurnover['year'],
				\structure\StructureUi::urlAnalyzeSelling($eStructure, $eSaleTurnover['year'], \structure\Member::SHOP).'?shop='.$eShop['id'],
				($eSaleTurnover['year'] === $year) ? 'selected' : '',
				labelTop: TRUE
			);
		}

		return \main\DesignUi::getFigures($figures, layout: 'overflow');
	}

	public function getPeriod(\structure\Structure $eStructure, int $year, \Collection $cItemMonth, \Collection $cItemMonthBefore, \Collection $cItemWeek, \Collection $cItemWeekBefore, \Search $search): string {

		$h = $this->getSearch($eStructure, $search);

		if($cItemMonth->empty()) {

			$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente n'a été enregistrée pour cette année"));

			return $h;

		}

		$h .= '<h2>'.s("Synthèse mensuelle").'</h2>';
		$h .= '<div class="analyze-chart-table analyze-chart-table-lead">';
			$h .= $this->getPeriodMonthTable($cItemMonth, search: $search, year: $year, cItemMonthCompare: $cItemMonthBefore, yearCompare: $year - 1);
			if($cItemMonthBefore->notEmpty()) {
				$h .= $this->getDoublePeriodMonthChart('turnover', $cItemMonth, $year, $cItemMonthBefore, $year - 1);
			} else {
				$h .= $this->getPeriodMonthChart('turnover', $cItemMonth);
			}
		$h .= '</div>';

		$h .= '<br/>';

		$h .= '<h2>'.s("Synthèse hebdomadaire").'</h2>';
		if($cItemMonthBefore->notEmpty()) {
			$h .= $this->getDoublePeriodWeekChart('turnover', $cItemWeek, $year, $cItemWeekBefore, $year - 1);
		} else {
			$h .= $this->getPeriodWeekChart('turnover', $cItemWeek);
		}

		return $h;

	}

	/**
	 * La case d'un mois sans valeur dans une grille sur douze mois de l'année `$year`. Un mois à venir n'a pas encore de valeur
	 * à écrire : sa case reste vide. Un mois passé sans valeur écrit le tiret. Sans année, la grille ne dit pas de quel mois
	 * elle parle et aucun mois n'est à venir. Les ventes se rangent par date de livraison, l'année est l'année civile.
	 */
	private function getMonthNone(?int $year, int $month): string {

		return ($year !== NULL and sprintf('%04d-%02d', $year, $month) > \Clock::month()) ? '' : \util\TextUi::none();

	}

	/**
	 * `$e` à NULL pour les ventes de toute la structure. `$eUnit` est l'unité des ventes d'un produit. `$cItemMonthCompare` et
	 * `$yearCompare` ne servent qu'à la carte du téléphone, qui lit les ventes de l'année comparée sous celles du mois.
	 */
	protected function getPeriodMonthTable(\Collection $cItemMonth, \product\Product|\plant\Plant|Customer|null $e = NULL, \Search $search = new \Search(), ?int $year = NULL, \product\Unit $eUnit = new \product\Unit(), \Collection $cItemMonthCompare = new \Collection(), ?int $yearCompare = NULL): string {

		$totalTurnover = $cItemMonth->sum('turnover');

		if($e === NULL) {
			$totalTurnoverPrivate = $cItemMonth->sum('turnoverPrivate');
			$totalTurnoverPro = $cItemMonth->sum('turnoverPro');
		}

		$hasCompare = $cItemMonthCompare->notEmpty();

		// Le nom d'un rang et, dans la carte, ce qu'il a vendu
		$getName = fn(string $name, \Collection $cItem) => \main\DesignUi::getCompareSubject($name, $this->getSalesDetail($cItem));

		$getSales = fn(float $quantity, float $turnover) => new \Collection([
			new Item(['unit' => $eUnit, 'quantity' => $quantity, 'average' => ($quantity > 0) ? $turnover / $quantity : NULL])
		]);

		// Ce que la carte écrit sous le nom d'un mois
		$detail = match($e === NULL ? NULL : $e::class) {
			\product\Product::class => $this->getCardVolume($year, $hasCompare),
			\plant\Plant::class => $this->getCardVolume($year, $hasCompare, hasPrice: FALSE),
			default => ''
		};

		// À côté du graphique, la table garde sa colonne et défile dans ce cadre plutôt que de le pousser hors de l'écran
		$overflow = ($e === NULL or $e instanceof Customer);

		$h = $overflow ? '<div class="util-overflow">' : '';

			$h .= '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasCompare ? ' util-table-compare-years' : '').($e instanceof \product\Product ? '' : ' util-table-stack-bands').'">';

				$h .= '<thead>';
					$h .= \main\DesignUi::getCompareHead(s("Mois"), (string)$year, $detail, $hasCompare ? (string)$yearCompare : '');
					$h .= '<tr>';
						$h .= '<th>'.s("Mois").'</th>';
						$h .= '<th class="text-end">'.s("Ventes").'</th>';
						$h .= '<th></th>';
						if($e === NULL and $search->isFiltered('type') === FALSE) {
							$h .= '<th class="text-end color-private">'.s("Dont<br/>particuliers").'</th>';
							$h .= '<th></th>';
							$h .= '<th class="color-pro">'.s("Dont<br/>professionnels").'</th>';
						}

						if($e instanceof \product\Product) {
							$h .= '<th class="text-end">'.s("Volume").'</th>';
							$h .= '<th class="text-end">'.s("Prix").'</th>';
						}

						if($e instanceof \plant\Plant) {
							$h .= '<th class="text-center" colspan="2">'.s("Volume").'</th>';
							$h .= '<th class="text-end">'.s("Prix").'</th>';
						}

					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					for($month = 1; $month <= 12; $month++) {

						if($cItemMonth->offsetExists($month)) {

							$eItemMonth = $cItemMonth[$month];
							$turnover = $eItemMonth['turnover'];

							if($e === NULL) {
								$turnoverPrivate = $eItemMonth['turnoverPrivate'];
								$turnoverPro = $eItemMonth['turnoverPro'];
							}

						} else {

							$eItemMonth = new Item();
							$turnover = NULL;

							if($e === NULL) {
								$turnoverPrivate = NULL;
								$turnoverPro = NULL;
							}

						}

						if($eItemMonth->empty()) {
							$cItemSold = new \Collection();
						} else if($e instanceof \product\Product) {
							$cItemSold = $getSales($eItemMonth['quantity'], $turnover);
						} else if($e instanceof \plant\Plant) {
							$cItemSold = $eItemMonth['cItem'];
						} else {
							$cItemSold = new \Collection();
						}

						$turnoverCompare = $cItemMonthCompare->offsetExists($month) ? $cItemMonthCompare[$month]['turnover'] : NULL;

						// Un mois sans vente ne prend pas de rang au téléphone
						$h .= '<tr'.(($turnover === NULL and $turnoverCompare === NULL) ? ' class="util-table-stack-table-only"' : '').'>';
							$h .= '<td>'.$getName(ucfirst(\util\DateUi::getMonthName($month)), $cItemSold).'</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								if($turnover !== NULL) {
									$h .= \util\TextUi::money($turnover, precision: 0);
								} else {
									$h .= $this->getMonthNone($year, $month);
								}
							$h .= '</td>';
							$h .= '<td class="util-table-stack-table-only">';
								if($turnover !== NULL and $totalTurnover > 0) {
									$h .= '<div class="util-annotation">';
										$h .= \util\TextUi::pc($turnover / $totalTurnover * 100);
									$h .= '</div>';
								}
							$h .= '</td>';

							if($e === NULL and $search->isFiltered('type') === FALSE) {

								$h .= '<td class="text-end color-private util-table-stack-table-only">';
									if($turnoverPrivate !== NULL) {
										$h .= \util\TextUi::money($turnoverPrivate, precision: 0);
									} else {
										$h .= $this->getMonthNone($year, $month);
									}
								$h .= '</td>';
								$h .= '<td class="td-min-content util-table-stack-table-only">';
									if((float)$turnover !== 0.0) {

										$partPrivate = round($turnoverPrivate / $turnover * 100);
										$partPro = 100 - $partPrivate;

										$h .= '<div class="analyze-values-balance" style="width: 10rem">';
											if($partPrivate > 0) {
												$h .= '<div class="analyze-values-private" style="width: '.$partPrivate.'%">'.s("{value}<small> %</small>", $partPrivate).'</div>';
											}
											if($partPro > 0) {
												$h .= '<div class="analyze-values-pro" style="width: '.$partPro.'%">'.s("{value}<small> %</small>", $partPro).'</div>';
											}
										$h .= '</div>';

									}
								$h .= '</td>';
								$h .= '<td class="color-pro util-table-stack-table-only">';
									if($turnoverPro !== NULL) {
										$h .= \util\TextUi::money($turnoverPro, precision: 0);
									} else {
										$h .= $this->getMonthNone($year, $month);
									}
								$h .= '</td>';

							} else if($e instanceof \product\Product) {

								if($eItemMonth->empty()) {
									$h .= '<td class="text-end util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>';
									$h .= '<td class="text-end util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>';
								} else {

									$h .= '<td class="text-end util-table-stack-table-only">';
										$h .= \product\UnitUi::getValue(round($eItemMonth['quantity']), $eUnit, short: TRUE);
									$h .= '</td>';
									$h .= '<td class="text-end util-table-stack-table-only">';
										$h .= ($eItemMonth['quantity'] > 0) ? \util\TextUi::money($turnover / $eItemMonth['quantity'], precision: 2) : \util\TextUi::none();
									$h .= '</td>';

								}

							} else if($e instanceof \plant\Plant) {

								if($eItemMonth->empty()) {
									$h .= '<td class="text-end util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>';
									$h .= '<td class="util-table-stack-table-only"></td>';
									$h .= '<td class="text-end util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>';
								} else {

									$cItem = $eItemMonth['cItem'];

									$h .= $this->getMonthlyQuantity(NULL, $cItem, 'util-table-stack-table-only');
									$h .= $this->getMonthlyAverage(NULL, $cItem, 'util-table-stack-table-only');

								}

							}

							if($hasCompare) {
								$h .= $this->getCardBefore($turnover, $turnoverCompare);
							}

						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold">';
						if($e instanceof \plant\Plant) {
							$cItemSold = $e['cItem'];
						} else if($e instanceof \product\Product) {
							// Additionnés en flottants, les mois finissent parfois juste sous le demi que la base atteint
							$totalQuantity = round($cItemMonth->sum('quantity'), 4);
							$cItemSold = $getSales($totalQuantity, $totalTurnover);
						} else {
							$cItemSold = new \Collection();
						}

						$h .= '<td>'.$getName(s("Total"), $cItemSold).'</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= \util\TextUi::money($totalTurnover, precision: 0);
						$h .= '</td>';
						$h .= '<td class="util-table-stack-table-only"></td>';

						if($e === NULL and $search->isFiltered('type') === FALSE) {

							$h .= '<td class="text-end color-private util-table-stack-table-only">';
								$h .= \util\TextUi::money($totalTurnoverPrivate, precision: 0);
							$h .= '</td>';
							$h .= '<td class="td-min-content util-table-stack-table-only">';
								if($totalTurnover > 0) {

									$partPrivate = round($totalTurnoverPrivate / $totalTurnover * 100);
									$partPro = 100 - $partPrivate;

									$h .= '<div class="analyze-values-balance" style="width: 10rem">';
										if($partPrivate > 0) {
											$h .= '<div class="analyze-values-private" style="width: '.$partPrivate.'%">'.s("{value}<small> %</small>", $partPrivate).'</div>';
										}
										if($partPro > 0) {
											$h .= '<div class="analyze-values-pro" style="width: '.$partPro.'%">'.s("{value}<small> %</small>", $partPro).'</div>';
										}
									$h .= '</div>';

								}
							$h .= '</td>';
							$h .= '<td class="color-pro util-table-stack-table-only">';
								$h .= \util\TextUi::money($totalTurnoverPro, precision: 0);
							$h .= '</td>';

						} else if($e instanceof \product\Product) {

							$h .= '<td class="text-end util-table-stack-table-only">';
								$h .= \product\UnitUi::getValue(round($totalQuantity), $eUnit, short: TRUE);
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-table-only">';
								$h .= ($totalQuantity > 0) ? \util\TextUi::money($totalTurnover / $totalQuantity, precision: 2) : \util\TextUi::none();
							$h .= '</td>';

						} else if($e instanceof \plant\Plant) {

							$h .= $this->getMonthlyQuantity(NULL, $e['cItem'], 'util-table-stack-table-only');
							$h .= $this->getMonthlyAverage(NULL, $e['cItem'], 'util-table-stack-table-only');

						}

						if($hasCompare) {
							$h .= $this->getCardBefore($totalTurnover, $cItemMonthCompare->sum('turnover'));
						}

					$h .= '</tr>';

				$h .= '</tbody>';

			$h .= '</table>';

		if($overflow) {
			$h .= '</div>';
		}

		return $h;

	}

	public function getPeriodMonthChart(string $chart, \Collection $cItemMonth, \structure\Structure $eStructureChart = new \structure\Structure()): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		[$values, $labels] = $this->extractMonthChartValues($cItemMonth, $chart);

		$title = match($chart) {
			\structure\Member::TURNOVER => s("Ventes"),
			\structure\Member::QUANTITY => s("Volumes")
		};

		$suffix = match($chart) {
			\structure\Member::TURNOVER => '€',
			\structure\Member::QUANTITY => ''
		};

		$h = '<div>';
			$h .= '<div class="analyze-bar">';
				$h .= '<canvas '.attr('onrender', 'UtilChart.createBar(this, "'.$title.'", '.json_encode($values).', '.json_encode($labels).', "'.$suffix.'")').'</canvas>';
			$h .= '</div>';
			$h .= $this->getChartLink($chart, $eStructureChart);
		$h .= '</div>';

		return $h;

	}

	public function getDoublePeriodMonthChart(?string $chart, \Collection $cItemMonthNow, int $yearNow, \Collection $cItemMonthBefore, int $yearBefore, \structure\Structure $eStructureChart = new \structure\Structure()): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		$chart ??= $eStructureChart->getView('viewAnalyzeChart');

		[$turnoversNow, $labelsNow] = $this->extractMonthChartValues($cItemMonthNow, $chart);
		[$turnoversBefore] = $this->extractMonthChartValues($cItemMonthBefore, $chart);

		$title = fn($year) => match($chart) {
			\structure\Member::TURNOVER => s("Ventes {value}", $year),
			\structure\Member::QUANTITY => s("Volumes {value}", $year)
		};

		$suffix = match($chart) {
			\structure\Member::TURNOVER => '€',
			\structure\Member::QUANTITY => ''
		};

		$h = '<div>';
			$h .= '<div class="analyze-bar">';
				$h .= '<canvas '.attr('onrender', 'UtilChart.createDoubleBar(this, "'.$title($yearNow).'", '.json_encode($turnoversNow).', "'.$title($yearBefore).'", '.json_encode($turnoversBefore).', '.json_encode($labelsNow).', "'.$suffix.'")').'</canvas>';
			$h .= '</div>';
			$h .= $this->getChartLink($chart, $eStructureChart);
		$h.= '</div>';

		return $h;

	}

	protected function getChartLink(string $chart, \structure\Structure $eStructure): string {

		if($eStructure->empty()) {
			return '';
		}

		$h = '<div class="text-center mt-1">';
			$h .= match($chart) {
				\structure\Member::TURNOVER => '<a '.attr('data-ajax', \util\HttpUi::setArgument(LIME_REQUEST, 'chart', \structure\Member::QUANTITY)).' data-ajax-method="get" style="text-decoration: underline; color: var(--muted)">'.s("Voir les volumes").'</a>',
				\structure\Member::QUANTITY => '<a '.attr('data-ajax', \util\HttpUi::setArgument(LIME_REQUEST, 'chart', \structure\Member::TURNOVER)).' data-ajax-method="get" style="text-decoration: underline; color: var(--muted)">'.s("Voir les ventes").'</a>'
			};
		$h.= '</div>';

		return $h;

	}

	protected function extractMonthChartValues(\Collection $cItemMonth, string $chart): array {

		$values = [];
		$labels = [];

		for($month = 1; $month <= 12; $month++) {

			if($cItemMonth->offsetExists($month)) {

				$eItemMonth = $cItemMonth[$month];

				$values[] = round($eItemMonth[$chart]);

			} else {
				$values[] = 0;
			}

			$labels[] = \util\DateUi::getMonthName($month, type: 'short');

		}

		return [$values, $labels];

	}

	public function getPeriodWeekChart(?string $chart, \Collection $cItemWeek): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		$weeks = $cItemWeek->offsetExists(53) ? 53 : 52;

		[$values, $labels] = $this->extractWeekChartValues($cItemWeek, $chart, $weeks);

		$title = match($chart) {
			\structure\Member::TURNOVER => s("Ventes"),
			\structure\Member::QUANTITY => s("Volumes")
		};

		$suffix = match($chart) {
			\structure\Member::TURNOVER => '€',
			\structure\Member::QUANTITY => ''
		};

		$h = '<div class="analyze-bar">';
			$h .= '<canvas '.attr('onrender', 'UtilChart.createBar(this, "'.$title.'", '.json_encode($values).', '.json_encode($labels).', "'.$suffix.'")').'</canvas>';
		$h .= '</div>';

		return $h;

	}

	public function getDoublePeriodWeekChart(?string $chart, \Collection $cItemWeekNow, int $yearNow, \Collection $cItemWeekBefore, int $yearBefore, \structure\Structure $eStructureChart = new \structure\Structure()): string {

		\Asset::lib('main', 'chart-4.5.1.umd.min.js');

		$weeks = ($cItemWeekNow->offsetExists(53) or $cItemWeekBefore->offsetExists(53)) ? 53 : 52;

		[$valuesNow, $labelsNow] = $this->extractWeekChartValues($cItemWeekNow, $chart, $weeks);
		[$valuesBefore] = $this->extractWeekChartValues($cItemWeekBefore, $chart, $weeks);

		$title = fn($year) => match($chart) {
			\structure\Member::TURNOVER => s("Ventes {value}", $year),
			\structure\Member::QUANTITY => s("Volumes {value}", $year)
		};

		$suffix = match($chart) {
			\structure\Member::TURNOVER => '€',
			\structure\Member::QUANTITY => ''
		};

		$h = '<div>';
			$h .= '<div class="analyze-bar">';
				$h .= '<canvas '.attr('onrender', 'UtilChart.createDoubleBar(this, "'.$title($yearNow).'", '.json_encode($valuesNow).', "'.$title($yearBefore).'", '.json_encode($valuesBefore).', '.json_encode($labelsNow).', "'.$suffix.'")').'</canvas>';
			$h .= '</div>';
			$h .= $this->getChartLink($chart, $eStructureChart);
		$h .= '</div>';

		return $h;

	}

	protected function extractWeekChartValues(\Collection $cItemWeek, string $chart, int $weeks): array {

		$values = [];
		$labels = [];

		for($week = 1; $week <= $weeks; $week++) {

			if($cItemWeek->offsetExists($week)) {

				$eItemWeek = $cItemWeek[$week];
				$values[] = round($eItemWeek[$chart]);

			} else {
				$values[] = 0;
			}

			$labels[] = $week;

		}

		return [$values, $labels];

	}

	public function getBestCustomers(\structure\Structure $eStructure, \Collection $ccItemCustomer, \Collection $ccItemCustomerMonthly, int $year, ?int $month, ?string $week, ?string $monthly, \Search $search): string {

		$h = $this->getSearch($eStructure, $search);

		if($ccItemCustomer->offsetExists($year) === FALSE) {

			$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente n'a été enregistrée pour cette année"));

			return $h;

		}

		$h .= '<h2>'.s("Meilleurs clients").'</h2>';

		$h .= '<div class="'.($monthly ? '' : 'analyze-chart-table').'">';
			if($monthly === NULL) {
				$h .= $this->getBestCustomersPie($ccItemCustomer, $year);
			}
			$h .= $this->getBestCustomersTable($ccItemCustomer, $year, ccItemCustomerMonthly: $ccItemCustomerMonthly, monthly: $monthly, search: $search, zoom: ($month === NULL and $week === NULL));
		$h .= '</div>';

		return $h;

	}

	protected function getBestCustomersTable(\Collection $ccItemCustomer, int $year, \Collection $ccItemCustomerMonthly = new \Collection(), ?string $monthly = NULL, ?\Search $search = NULL, bool $zoom = TRUE): string {

		$search ??= new \Search()
			->sort(GET('sort'))
			->validateSort(['customer', 'turnover'], 'turnover-');

		$ccItemCustomer[$year]->sort($search->buildSort([
			'customer' => fn($direction) => [
				'customer' => ['name' => $direction]
			]
		]));

		$hasBefore = $ccItemCustomer->offsetExists($year - 1);

		$turnover = $ccItemCustomer[$year]->sum('turnover');
		$turnoverBefore = $hasBefore ? $ccItemCustomer[$year - 1]->sum('turnover') : 0;

		$h = $monthly ? '<div class="util-overflow-lg">' : '<div>';

			$monthlyClass = match($monthly) {
				'turnover' => 'analyze-month-table-5',
				NULL => '',
			};

			$h .= '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasBefore ? ' util-table-compare-years' : '').($zoom ? ' util-table-compare-open' : '').' util-table-stack-bands '.$monthlyClass.'">';

				$h .= '<thead>';

					$h .= \main\DesignUi::getCompareHead(
						s("Client"),
						$hasBefore ? s("Ventes {value}", $year) : s("Ventes"),
						before: $hasBefore ? (string)($year - 1) : ''
					);

					$h .= '<tr>';
						$h .= '<th rowspan="2">'.$search->linkSort('customer', s("Client")).'</th>';
						$h .= '<th colspan="'.($monthly === NULL ? 4 : 2 + 12).'" class="text-center">'.s("Ventes").'</th>';
						$h .= '<th rowspan="2"></th>';
					$h .= '</tr>';

					$h .= '<tr>';
						$h .= '<th class="text-end">';
							$h .= $search->linkSort('turnover', $year, SORT_DESC);
						$h .= '</th>';
						$h .= '<th>';
							$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'turnover');
						$h .= '</th>';

						switch($monthly) {

							case 'turnover' :

								for($month = 1; $month <= 12; $month++) {
									$h .= '<th class="text-center">'.\util\DateUi::getMonthName($month, type: 'short').'</th>';
								}

								break;

							default :

								$h .= '<th class="text-end">'.($year - 1).'</th>';
								$h .= '<th></th>';

								break;

						}

					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

				foreach($ccItemCustomer[$year] as $eItem) {

					$eCustomer = $eItem['customer'];
					$eItemBefore = $ccItemCustomer[$year - 1][$eCustomer['id']] ?? new Item();

					$h .= '<tr>';
						$h .= '<td>';
							$h .= \main\DesignUi::getCompareSubject($zoom ? '<a href="'.CustomerUi::url($eCustomer).'" class="util-table-row-name">'.encode($eCustomer->getName()).'</a>' : CustomerUi::link($eCustomer));
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= \util\TextUi::money($eItem['turnover'], precision: 0);
						$h .= '</td>';
						$h .= '<td class="util-annotation util-table-stack-table-only">';
							if($turnover > 0) {
								$h .= \util\TextUi::pc($eItem['turnover'] / $turnover * 100, 0);
							}
						$h .= '</td>';

						switch($monthly) {

							case 'turnover' :

								for($month = 1; $month <= 12; $month++) {

									$eItemMonthly = $ccItemCustomerMonthly[$eCustomer['id']][$month] ?? new Item();

									if($eItemMonthly->notEmpty()) {
										$h .= '<td class="text-end analyze-month-value util-table-stack-table-only">'.\util\TextUi::money($eItemMonthly['turnover'], precision: 0).'</td>';
									} else {
										// Centré comme son mois : en fin de cellule, le tiret se lirait comme le signe du montant suivant
										$h .= '<td class="text-center analyze-month-value util-table-stack-table-only">'.$this->getMonthNone($year, $month).'</td>';
									}

								}

								break;

							default :

								if($eItemBefore->notEmpty()) {
									$h .= '<td class="text-end util-table-stack-table-only">';
										$h .= \util\TextUi::money($eItemBefore['turnover'], precision: 0);
									$h .= '</td>';
									$h .= '<td class="util-annotation util-table-stack-table-only">';
										if($turnoverBefore > 0) {
											$h .= \util\TextUi::pc($eItemBefore['turnover'] / $turnoverBefore * 100, 0);
										}
									$h .= '</td>';
								} else {
									$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::none().'</td>';
									$h .= '<td class="util-table-stack-table-only"></td>';
								}

								break;

						}

						$url = '/selling/customer:analyze?id='.$eCustomer['id'].'&year='.$year;

						$h .= '<td class="td-min-content util-table-stack-table-only">';
							if($zoom) {
								$h .= '<a '.attr('href', $url).' class="btn btn-only-icon btn-sm btn-outline-primary">'.\Asset::icon('search').'</a>';
							}
						$h .= '</td>';

						if($hasBefore) {
							$h .= $this->getCardBefore($eItem['turnover'], $eItemBefore->empty() ? NULL : $eItemBefore['turnover']);
						}

						if($zoom) {
							$h .= \main\DesignUi::getCompareOpen($url);
						}

					$h .= '</tr>';

				}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le titre d'un bloc d'une fiche. Au téléphone, la tête de sa liste le porte avec les deux années au bout, ce qu'aucune feuille
	 * de style ne sait tirer d'un titre posé avant le tableau.
	 */
	private function getBlockTitle(string $title): string {
		return '<h3 class="hide-sm-down">'.$title.'</h3>';
	}

	private function getBlockHead(string $title, int $year, ?int $yearCompare, string $detail = ''): string {
		return \main\DesignUi::getCompareHead('<h3>'.$title.'</h3>', (string)$year, $detail, (string)$yearCompare);
	}

	/**
	 * Ce que la tête nomme sous le sujet d'une carte : les volumes des rangs, et leur prix quand il les suit. L'année ne s'écrit
	 * que face à une autre, qui se lit sur la même ligne.
	 */
	private function getCardVolume(?int $year, bool $hasCompare, bool $hasPrice = TRUE): string {

		if($hasCompare) {
			return $hasPrice ? s("Volume et prix {value}", $year) : s("Volume {value}", $year);
		} else {
			return $hasPrice ? s("Volume et prix") : s("Volume");
		}

	}

	/**
	 * Les volumes d'une espèce ou d'un produit et leur prix moyen, une ligne par unité, face à l'année comparée. Le bureau les lit
	 * sur la ligne « Total » de la synthèse mensuelle : la liste ne sert qu'au téléphone, où un rang n'a pas la place des deux.
	 */
	private function getVolumesTable(\Collection $cItemVolume, \Collection $cItemVolumeCompare, int $year, int $yearCompare): string {

		$hasCompare = $cItemVolumeCompare->notEmpty();

		$getVolume = fn(float $quantity, \product\Unit $eUnit) => \product\UnitUi::getValue(round($quantity), $eUnit->empty() ? 'empty' : $eUnit, short: TRUE);
		$getPrice = fn(?float $average) => ($average === NULL) ? \util\TextUi::none() : \util\TextUi::money($average, precision: 2);

		$h = '<table class="hide-md-up util-table-stack util-list-cards util-table-compare'.($hasCompare ? ' util-table-compare-years' : '').' mb-2">';
			$h .= '<thead>'.$this->getBlockHead(s("Volume et prix"), $year, $hasCompare ? $yearCompare : NULL).'</thead>';
			$h .= '<tbody>';

				foreach($cItemVolume as $key => $eItemVolume) {

					$eItemVolumeCompare = $cItemVolumeCompare->offsetExists($key) ? $cItemVolumeCompare[$key] : new Item();

					$detail = '';

					if($eItemVolumeCompare->notEmpty()) {
						$detail = \main\DesignUi::getVariationPercent($eItemVolume['quantity'], $eItemVolumeCompare['quantity']).' <span class="color-muted">'.$getVolume($eItemVolumeCompare['quantity'], $eItemVolume['unit']).'</span>';
					}

					$h .= '<tr>';
						$h .= '<td>'.\main\DesignUi::getCompareSubject($getVolume($eItemVolume['quantity'], $eItemVolume['unit']), $detail).'</td>';
						$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.$getPrice($eItemVolume['average']).'</td>';

						if($hasCompare) {
							$h .= '<td class="util-table-compare-before">';
								if($eItemVolumeCompare->empty()) {
									$h .= \util\TextUi::none();
								} else {
									$h .= \main\DesignUi::getVariationPercent($eItemVolume['average'], $eItemVolumeCompare['average']).' '.$getPrice($eItemVolumeCompare['average']);
								}
							$h .= '</td>';
						}

					$h .= '</tr>';

				}

			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	/**
	 * Les ventes d'une espèce ou d'un produit par client, puis celles des particuliers et des professionnels. Un produit y ajoute
	 * le volume et le prix (`$hasVolume`), dans son unité, qu'une espèce ne donne pas : ses produits en ont plusieurs.
	 */
	protected function getBestCustomersByItemTable(\Collection $ccItemCustomer, \Collection $ccItemType, int $year, int $yearCompare, bool $hasVolume = FALSE, \product\Unit $eUnit = new \product\Unit(), ?int $limit = NULL): string {

		$hasCompare = $ccItemCustomer->offsetExists($yearCompare);

		$turnover = $ccItemCustomer[$year]->sum('turnover');
		$turnoverCompare = $hasCompare ? $ccItemCustomer[$yearCompare]->sum('turnover') : 0;

		$line = function(string $name, Item $eItem, Item $eItemCompare) use($hasVolume, $eUnit, $hasCompare, $turnover, $turnoverCompare) {

			$detail = '';

			if($hasVolume) {

				$average = ($eItem['quantity'] > 0) ? round($eItem['turnover'] / $eItem['quantity'], 2) : NULL;

				$detail = $this->getSalesDetail(new \Collection([
					new Item(['unit' => $eUnit, 'quantity' => $eItem['quantity'], 'average' => $average])
				]));

			}

			$h = '<td>'.\main\DesignUi::getCompareSubject($name, $detail).'</td>';
			$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
				$h .= \util\TextUi::money($eItem['turnover'], precision: 0);
			$h .= '</td>';
			$h .= '<td class="util-table-stack-table-only">';
				$h .= '<div class="util-annotation">';
					$h .= ($turnover > 0) ? \util\TextUi::pc($eItem['turnover'] / $turnover * 100) : '';
				$h .= '</div>';
			$h .= '</td>';

			if($eItemCompare->notEmpty()) {
				$h .= '<td class="text-end util-table-stack-table-only">';
					$h .= \util\TextUi::money($eItemCompare['turnover'], precision: 0);
				$h .= '</td>';
				$h .= '<td class="util-table-stack-table-only">';
					$h .= '<div class="util-annotation">';
						$h .= ($turnoverCompare > 0) ? \util\TextUi::pc($eItemCompare['turnover'] / $turnoverCompare * 100) : '';
					$h .= '</div>';
				$h .= '</td>';
			} else {
				$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::none().'</td>';
				$h .= '<td class="util-table-stack-table-only"></td>';
			}

			if($hasVolume) {

				$h .= '<td class="text-end util-table-stack-table-only">';
					$h .= \product\UnitUi::getValue(round($eItem['quantity']), $eUnit, short: TRUE);
				$h .= '</td>';

				$h .= '<td class="text-end util-table-stack-table-only">';
					$h .= ($average === NULL) ? \util\TextUi::none() : \util\TextUi::money($average);
				$h .= '</td>';

			}

			if($hasCompare) {
				$h .= $this->getCardBefore($eItem['turnover'], $eItemCompare->empty() ? NULL : $eItemCompare['turnover']);
			}

			return $h;

		};

		$h = '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasCompare ? ' util-table-compare-years' : '').' util-table-compare-open'.($hasVolume ? '' : ' util-table-stack-bands').'">';

			$h .= '<thead>';

				$h .= $this->getBlockHead(s("Ventes par client"), $year, $hasCompare ? $yearCompare : NULL, $hasVolume ? $this->getCardVolume($year, $hasCompare) : '');

				$h .= '<tr>';
					$h .= '<th rowspan="2">'.s("Client").'</th>';
					$h .= '<th colspan="4" class="text-center">'.s("Ventes").'</th>';
					if($hasVolume) {
						$h .= '<th class="text-end">'.s("Volume").'</th>';
						$h .= '<th class="text-end">'.s("Prix").'</th>';
					}
				$h .= '</tr>';

				$h .= '<tr>';
					$h .= '<th class="text-end">'.$year.'</th>';
					$h .= '<th></th>';
					$h .= '<th class="text-end">'.$yearCompare.'</th>';
					$h .= '<th></th>';
					if($hasVolume) {
						$h .= '<th class="text-end">'.$year.'</th>';
						$h .= '<th class="text-end">'.$year.'</th>';
					}
				$h .= '</tr>';

			$h .= '</thead>';
			$h .= '<tbody>';

				$again = $limit;

				foreach($ccItemCustomer[$year] as $eItem) {

					if($again !== NULL and $again-- === 0) {
						break;
					}

					$eCustomer = $eItem['customer'];

					$h .= '<tr>';
						$h .= $line(CustomerUi::link($eCustomer), $eItem, $ccItemCustomer[$yearCompare][$eCustomer['id']] ?? new Item());
						$h .= \main\DesignUi::getCompareOpen(CustomerUi::url($eCustomer));
					$h .= '</tr>';

				}

				foreach(($ccItemType[$year] ?? new \Collection()) as $eItem) {

					$name = match($eItem['type']) {
						Customer::PRIVATE => s("Clients particuliers"),
						Customer::PRO => s("Clients professionnels")
					};

					$h .= '<tr class="color-'.$eItem['type'].'" style="'.($eItem['type'] === Customer::PRIVATE ? 'border-top: 0.25rem solid var(--primary)' : '').'">';
						$h .= $line('<span class="color-'.$eItem['type'].'">'.$name.'</span>', $eItem, $ccItemType[$yearCompare][$eItem['type']] ?? new Item());
					$h .= '</tr>';

				}

			$h .= '</tbody>';
		$h .= '</table>';

		if($limit !== NULL and $ccItemCustomer[$year]->count() > $limit) {
			// Un seul enfant pour la grille : la note reste sous son tableau, et ne tombe pas sous le camembert au téléphone
			$h = '<div>'.$h.'<p class="util-annotation">'.p("+ {value} autre client", "+ {value} autres clients", $ccItemCustomer[$year]->count() - $limit).'</p></div>';
		}

		return $h;

	}

	protected function getBestProductsByPlantTable(\Collection $cItemTurnover, \Collection $cItemTurnoverCompare, int $year, int $yearCompare): string {

		$turnover = $cItemTurnover->sum('turnover');
		$hasCompare = $cItemTurnoverCompare->notEmpty();

		$h = '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasCompare ? ' util-table-compare-years' : '').' util-table-compare-open util-table-stack-bands">';

			$h .= '<thead>';

				$h .= $this->getBlockHead(s("Ventes par produit"), $year, $hasCompare ? $yearCompare : NULL, $this->getCardVolume($year, $hasCompare));

				$h .= '<tr>';
					$h .= '<th rowspan="2">'.s("Produit").'</th>';
					$h .= '<th class="text-end">'.s("Volume").'</th>';
					$h .= '<th class="text-end">'.s("Ventes").'</th>';
					$h .= '<th></th>';
					$h .= '<th class="text-end">'.s("Prix").'</th>';
				$h .= '</tr>';

			$h .= '</thead>';
			$h .= '<tbody>';

				foreach($cItemTurnover as $key => $eItem) {

					$h .= '<tr>';
						$h .= '<td>'.$this->getBestProductName($eItem['product'], $this->getSalesDetail(new \Collection([$eItem]))).'</td>';
						$h .= '<td class="text-end util-table-stack-table-only">';
							$h .= \product\UnitUi::getValue(round($eItem['quantity']), $eItem['unit'], short: TRUE);
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
							$h .= \util\TextUi::money($eItem['turnover'], precision: 0);
						$h .= '</td>';
						$h .= '<td class="util-annotation util-table-stack-table-only">';
							$h .= ($turnover > 0 ? \util\TextUi::pc($eItem['turnover'] / $turnover * 100) : '');
						$h .= '</td>';
						$h .= '<td class="text-end util-table-stack-table-only">';
							$h .= ($eItem['average'] !== NULL) ? \util\TextUi::money($eItem['average'], precision: 2) : \util\TextUi::none();
						$h .= '</td>';
						if($hasCompare) {
							$h .= $this->getCardBefore($eItem['turnover'], $cItemTurnoverCompare->offsetExists($key) ? $cItemTurnoverCompare[$key]['turnover'] : NULL);
						}
						$h .= \main\DesignUi::getCompareOpen(\product\ProductUi::url($eItem['product']));
					$h .= '</tr>';

				}

			$h .= '</tbody>';

			$stopped = '';

			foreach($cItemTurnoverCompare as $key => $eItemCompare) {
				if($cItemTurnover->offsetExists($key) === FALSE) {
					$stopped .= $this->getCardStopped($this->getBestProductName($eItemCompare['product']), $eItemCompare['turnover'], \product\ProductUi::url($eItemCompare['product']));
				}
			}

			if($stopped !== '') {
				$h .= '<tbody class="util-table-stack-card-only">'.$stopped.'</tbody>';
			}

		$h .= '</table>';

		return $h;

	}

	public function getBestCustomersPie(\Collection $ccItemCustomer, int $year): string {

		$cItemCustomer = $ccItemCustomer[$year];

		return new \main\ChartUi()->buildPie(
			s("Répartition des ventes par client en {value}", $year),
			$cItemCustomer,
			'turnover',
			fn($eTimesheet) => $eTimesheet['customer']->getName()
		);

	}

	public function getEmptyShop(): string {

		$h = \main\DesignUi::getBlockEmpty(s("Vous n'avez pas ouvert de boutique en ligne sur {siteName}"));

		return $h;

	}

	public function getShop(\structure\Structure $eStructure, \Collection $cShop, \shop\Shop $eShopSelected, \Collection $cSaleTurnover, \Collection $cItemProduct, \Collection $cItemProductMonthly, \Collection $cPlant, \Collection $cccItemPlantMonthly, \Collection $ccItemCustomer, int $year, ?string $monthly): string {

		if($cShop->count() === 1) {
			$shopTitle = encode($eShopSelected['name']);
		} else {

			$shopTitle = '<a data-dropdown="bottom-start" class="dropdown-toggle" data-dropdown-hover="true">'.encode($eShopSelected['name']).'</a>';
			$shopTitle .= ' <div class="dropdown-list">';
				foreach($cShop as $eShop) {
					$shopTitle .= '<a href="'.\structure\StructureUi::urlAnalyzeSelling($eStructure, $year, \structure\Member::SHOP).'?shop='.$eShop['id'].'" class="dropdown-item '.($eShopSelected->is($eShop) ? 'selected' : '').'">'.encode($eShop['name']).'</a>';
				}
			$shopTitle .= '</div>';

		}

		$h = \main\DesignUi::getTitle(
			'h2',
			$shopTitle,
			'<div>'.($cItemProduct->contains(fn($eItemProduct) => $eItemProduct['containsComposition'] or $eItemProduct['containsIngredient']) ? SaleUi::getCompositionSwitch($eStructure, 'btn-outline-primary').' ' : '').'</div>'
		);

		$h .= $this->getShopTurnover($eStructure, $eShopSelected, $cSaleTurnover, $year);

		if($cItemProduct->empty() and $cPlant->empty()) {

			$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente en ligne n'a été enregistrée pour cette année"));

			return $h;

		} else {

			$h .= '<div class="tabs tabs-h" id="selling-analyze" onrender="'.encode('Lime.Tab.restore(this, "analyze-product", "'.GET('tab', ['analyze-product', 'analyze-plant'], '').'")').'">';

				$h .= '<div class="tabs-item">';
					$h .= \main\DesignUi::getTabItem('analyze-product', s("Par produit"), TRUE);
					if($cPlant->notEmpty()) {
						$h .= \main\DesignUi::getTabItem('analyze-plant', s("Par espèce"));
					}
					$h .= \main\DesignUi::getTabItem('analyze-customer', s("Par client"));
				$h .= '</div>';

				$h .= '<div class="tab-panel selected '.($monthly ? '' : 'analyze-chart-table').'" data-tab="analyze-product">';
					if($cItemProduct->empty()) {
						$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente de produit n'a été enregistrée pour cette année"));
					} else {

						if($monthly === NULL) {
							$h .= $this->getBestProductsPie($cItemProduct);
						}

						$h .= $this->getBestProductsTable($cItemProduct, $year, cItemProductMonthly: $cItemProductMonthly, monthly: $monthly, zoom: FALSE);

					}

				$h .= '</div>';

				if($cPlant->notEmpty()) {
					$h .= '<div class="tab-panel '.($monthly ? '' : 'analyze-chart-table').'" data-tab="analyze-plant">';
						if($monthly === NULL) {
							$h .= $this->getBestPlantsPie($cPlant);
						}
						$h .= $this->getBestPlantsTable($cPlant, $year, cccItemPlantMonthly: $cccItemPlantMonthly, monthly: $monthly, zoom: FALSE);
					$h .= '</div>';
				}

				$h .= '<div class="tab-panel analyze-chart-table" data-tab="analyze-customer">';
					if($ccItemCustomer->empty()) {
						$h .= \main\DesignUi::getBlockEmpty(s("Aucun client n'a été trouvé pour cette année"));
					} else {
						$h .= $this->getBestCustomersPie($ccItemCustomer, $year);
						$h .= $this->getBestCustomersTable($ccItemCustomer, $year, zoom: FALSE);
					}
				$h .= '</div>';

			$h .= '</div>';

		}

		return $h;

	}

	public function getBestSeller(\structure\Structure $eStructure, \Collection $cItemProduct, \Collection $cItemProductMonthly, \Collection $cPlant, \Collection $cccItemPlantMonthly, \Collection $cItemCategory, int $year, \Collection $cItemProductCompare, \Collection $cPlantCompare, \Collection $cItemCategoryCompare, ?int $yearCompare, array $years, ?string $monthly, ?string $month, ?string $week, \Search $search, \Collection $ccItemProductVariant = new \Collection()): string {

		$h = $this->getSearch($eStructure, $search);

		if($cItemProduct->empty() and $cPlant->empty()) {

			$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente sur des cultures en production n'a été enregistrée sur cette période"));

			return $h;

		}

		$actions = '';

		if(
			$cItemProduct->contains(fn($eItemProduct) => $eItemProduct['containsComposition'] or $eItemProduct['containsIngredient']) or
			$cItemProductCompare->contains(fn($eItemProduct) => $eItemProduct['containsComposition'] or $eItemProduct['containsIngredient'])
		) {
			$actions .= SaleUi::getCompositionSwitch($eStructure, 'btn-outline-primary').' ';
		}

		if(count($years) > 1) {
			$actions .= '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">'.s("Comparer").'</a>';
			$actions .= ' <div class="dropdown-list">';
				foreach($years as $selectedYear => $sales) {
					if($year !== $selectedYear) {
						$actions .= '<a '.attr('href', \structure\StructureUi::urlAnalyzeSelling($eStructure, $year, \structure\Member::ITEM).'/compare/'.$selectedYear.LIME_REQUEST_ARGS).' class="dropdown-item'.($selectedYear === $yearCompare ? ' selected' : '').'">'.s("avec {value}", $selectedYear).'</a>';
					}
				}
				if($cItemProductCompare->notEmpty()) {
					$actions .= '<a '.attr('href', \structure\StructureUi::urlAnalyzeSelling($eStructure, $year, \structure\Member::ITEM).LIME_REQUEST_ARGS).' class="dropdown-item">'.s("ne plus comparer").'</a>';
				}
			$actions .= '</div>';
		}

		$h .= \main\DesignUi::getTitle('h2', s("Meilleures ventes"), '<div>'.$actions.'</div>');

		// Sans aucun produit vendu rangé dans une catégorie, l'onglet n'aurait qu'une ligne « Sans catégorie »
		$hasCategory = $cItemCategory->contains(fn($eItemCategory) => $eItemCategory['category']->notEmpty());

		$h .= '<div class="tabs tabs-h" id="selling-analyze" onrender="'.encode('Lime.Tab.restore(this, "analyze-product", "'.GET('tab', ['analyze-product', 'analyze-plant', 'analyze-category'], '').'")').'">';

			$h .= '<div class="tabs-item tabs-item-sticked">';
				$h .= \main\DesignUi::getTabItem('analyze-product', s("Par produit"), TRUE);
				if($cPlant->notEmpty()) {
					$h .= \main\DesignUi::getTabItem('analyze-plant', s("Par espèce"));
				}
				if($hasCategory) {
					$h .= \main\DesignUi::getTabItem('analyze-category', s("Par catégorie"));
				}
			$h .= '</div>';

			if($yearCompare === NULL) {

				$h .= '<div class="tab-panel selected '.($monthly ? '' : 'analyze-chart-table').'" data-tab="analyze-product">';
					if($cItemProduct->empty()) {
						$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente de produit n'a été enregistrée pour cette année"));
					} else {
						if($monthly === NULL) {
							$h .= $this->getBestProductsPie($cItemProduct);
						}
						$h .= $this->getBestProductsTable($cItemProduct, $year, cItemProductMonthly: $cItemProductMonthly, monthly: $monthly, search: clone $search, zoom: ($month === NULL and $week === NULL), ccItemProductVariant: $ccItemProductVariant, month: $month, week: $week, variantsUrl: '/ferme/'.$eStructure['id'].'/analyses/ventes/variantesAi');
					}
				$h .= '</div>';

				if($cPlant->notEmpty()) {
					$h .= '<div class="tab-panel '.($monthly ? '' : 'analyze-chart-table').'" data-tab="analyze-plant">';
						if($monthly === NULL) {
							$h .= $this->getBestPlantsPie($cPlant);
						}
						$h .= $this->getBestPlantsTable($cPlant, $year, cccItemPlantMonthly: $cccItemPlantMonthly, monthly: $monthly, search: clone $search, zoom: ($month === NULL and $week === NULL));
					$h .= '</div>';
				}

				if($hasCategory) {
					$h .= '<div class="tab-panel analyze-chart-table" data-tab="analyze-category">';
						$h .= $this->getBestCategoriesPie($cItemCategory);
						$h .= $this->getBestCategoriesTable($cItemCategory, $year, search: clone $search);
					$h .= '</div>';
				}

			} else {

				$h .= '<div class="tab-panel selected" data-tab="analyze-product">';
					if($cItemProduct->empty()) {
						$h .= \main\DesignUi::getBlockEmpty(s("Aucune vente de produit n'a été enregistrée pour cette année"));
					} else {
						$h .= $this->getBestProductsTable($cItemProduct, $year, cItemProductCompare: $cItemProductCompare, yearCompare: $yearCompare, search: clone $search, zoom: ($month === NULL and $week === NULL));
					}
				$h .= '</div>';

				if($cPlant->notEmpty()) {
					$h .= '<div class="tab-panel selected" data-tab="analyze-plant">';
						$h .= $this->getBestPlantsTable($cPlant, $year, cPlantCompare: $cPlantCompare, yearCompare: $yearCompare, search: clone $search, zoom: ($month === NULL and $week === NULL));
					$h .= '</div>';
				}

				if($hasCategory) {
					$h .= '<div class="tab-panel" data-tab="analyze-category">';
						$h .= $this->getBestCategoriesTable($cItemCategory, $year, cItemCategoryCompare: $cItemCategoryCompare, yearCompare: $yearCompare);
					$h .= '</div>';
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qu'un rang vend, sous son nom dans la carte du téléphone : « 712 kg à 9,80 € ». Un prix ne vaut que pour une unité :
	 * au-delà, les volumes seuls, trois au plus. Une vente sans unité se compte en « u. », sans quoi son nombre se lirait nu
	 * à côté des autres.
	 */
	private function getSalesDetail(\Collection $cItem, bool $exact = FALSE, bool $average = TRUE): string {

		$volumes = [];

		foreach($cItem as $eItem) {
			if($eItem['quantity'] !== NULL) {
				$volumes[] = \product\UnitUi::getValue($exact ? $eItem['quantity'] : round($eItem['quantity']), $eItem['unit']->empty() ? 'empty' : $eItem['unit'], short: TRUE);
			}
		}

		if($volumes === []) {
			return '';
		}

		if($cItem->count() === 1) {

			$eItem = $cItem->first();

			if($average and $eItem['average'] !== NULL) {
				return s("{volume} à {price}", ['volume' => $volumes[0], 'price' => \util\TextUi::money(round($eItem['average'], 2))]);
			}

			return $volumes[0];

		}

		$more = count($volumes) - 3;

		return implode(' · ', array_slice($volumes, 0, 3)).($more > 0 ? ' · '.p("{value} autre unité", "{value} autres unités", $more) : '');

	}

	/**
	 * Les ventes de l'année comparée dans la carte, sous celles de l'année et précédées de leur écart. `$turnover` à NULL pour ce
	 * qui ne s'est plus vendu, `$turnoverCompare` à NULL pour ce qui ne se vendait pas.
	 */
	private function getCardBefore(?float $turnover, ?float $turnoverCompare): string {

		$h = '<td class="util-table-compare-before util-table-stack-card-only">';
			if($turnoverCompare === NULL) {
				$h .= \util\TextUi::none();
			} else {
				$h .= \main\DesignUi::getVariationPercent($turnover, $turnoverCompare).' '.\util\TextUi::money($turnoverCompare, precision: 0);
			}
		$h .= '</td>';

		return $h;

	}

	/**
	 * Ce qui s'est vendu l'année comparée et plus l'année lue, en fin de liste au téléphone, sans quoi la comparaison tairait
	 * une vente arrêtée.
	 */
	private function getCardStopped(string $name, float $turnoverCompare, ?string $url): string {

		$h = '<tr>';
			$h .= '<td>'.$name.'</td>';
			$h .= '<td class="util-table-stack-action util-table-stack-action-text">'.\util\TextUi::none().'</td>';
			$h .= $this->getCardBefore(NULL, $turnoverCompare);
			if($url !== NULL) {
				$h .= \main\DesignUi::getCompareOpen($url);
			}
		$h .= '</tr>';

		return $h;

	}

	private function getProductUrl(\product\Product $eProduct, int $year, \Search $search, ?int $yearCompare = NULL): string {
		return '/selling/product:analyze?id='.$eProduct['id'].'&year='.$year.'&type='.$search->get('type').($yearCompare === NULL ? '' : '&compare='.$yearCompare);
	}

	private function getPlantUrl(\plant\Plant $ePlant, int $year, \Search $search, ?int $yearCompare = NULL): string {
		return '/selling/plant:analyze?structure='.\structure\Structure::getConnected()['id'].'&id='.$ePlant['id'].'&year='.$year.'&type='.$search->get('type').($yearCompare === NULL ? '' : '&compare='.$yearCompare);
	}

	/**
	 * Les valeurs d'une ligne du tableau des meilleures ventes. Une analyse arrondit le chiffre d'affaires à l'euro et la
	 * quantité à l'unité, `exact` les écrit au centime et à la décimale près : sur un seul marché, une consigne à
	 * -0,60 € ou 0,755 kg de tomates se lisent tels quels.
	 */
	private function getProductValues(Item $eItem, bool $compare, float $totalTurnover, \Collection $cItemProductMonthly, ?string $monthly, array $hide, bool $exact, bool $before = FALSE, ?int $year = NULL): string {

		// La carte du téléphone ne garde de ces colonnes que les ventes de l'année
		$class = 'util-table-stack-table-only'.($before ? ' color-muted' : '');

		if($eItem->empty()) {
			$h = '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
			$h .= '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
			$h .= '<td class="pl-0 '.$class.'"></td>';
			$h .= '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
			return $h;
		}

		$turnover = fn($eItem) => $exact ? \util\TextUi::money($eItem['turnover']) : \util\TextUi::money($eItem['turnover'], precision: 0);
		$quantity = fn($eItem) => ($eItem['quantity'] !== NULL) ? ($exact ? \util\TextUi::number($eItem['quantity'], NULL) : \util\TextUi::number(round($eItem['quantity']), 0)) : \util\TextUi::none();
		$average = fn($eItem) => ($eItem['average'] !== NULL) ? \util\TextUi::money(round($eItem['average'], 2)) : \util\TextUi::none();

		$h = '';

		if($monthly === NULL or $monthly === 'turnover') {
			$h .= '<td class="text-end '.($before ? $class : 'util-table-stack-action util-table-stack-action-text').'">';
				$h .= $turnover($eItem);
			$h .= '</td>';
			if($compare === FALSE) {
				$h .= '<td class="util-annotation '.$class.'">';
					if($totalTurnover > 0) {
						$h .= \util\TextUi::pc($eItem['turnover'] / $totalTurnover * 100);
					}
				$h .= '</td>';
			}
		}

		if($monthly === NULL or $monthly === 'quantity') {
			$h .= '<td class="text-end '.$class.'">';
				$h .= $quantity($eItem);
			$h .= '</td>';
			$h .= '<td class="'.$class.' pl-0">';
				if($eItem['unit']->notEmpty()) {
					$h .= \product\UnitUi::getSingular($eItem['unit'], short: TRUE);
				}
			$h .= '</td>';
		}

		if(
			in_array('average', $hide) === FALSE and
			($monthly === NULL or $monthly === 'average')
		) {
			// En vue mensuelle, un prix absent se centre comme un mois sans valeur et n'a pas d'unité : en fin de cellule, le tiret
			// se lirait comme le signe du prix de janvier
			$absent = ($monthly !== NULL and $eItem['average'] === NULL);
			$h .= '<td class="'.($absent ? 'text-center' : 'text-end').' '.$class.'">';
				$h .= $average($eItem);
				if($monthly and $absent === FALSE) {
					$h .= \product\UnitUi::getBy($eItem['unit'], short: TRUE);
				}
			$h .= '</td>';
		}

		if($monthly) {

			if($eItem['product']['id'] !== NULL) {

				$unitMonthly = $eItem['unit']->empty() ? 0 : $eItem['unit']['id'];

				for($month = 1; $month <= 12; $month++) {

					$eItemMonthly = $cItemProductMonthly[$eItem['product']['id']][$unitMonthly][$month] ?? new Item();

					// Un mois sans valeur centre son tiret comme l'en-tête de son mois : en fin de cellule, le tiret se lirait comme le
					// signe du nombre suivant. $monthly nomme la propriété que la cellule affiche
					if($eItemMonthly->empty() or $eItemMonthly[$monthly] === NULL) {
						$h .= '<td class="text-center analyze-month-value '.$class.'">'.$this->getMonthNone($year, $month).'</td>';
					} else {
						$h .= '<td class="text-end analyze-month-value '.$class.'">';
							$h .= match($monthly) {
								'turnover' => $turnover($eItemMonthly),
								'quantity' => $quantity($eItemMonthly),
								'average' => $average($eItemMonthly),
							};
						$h .= '</td>';
					}

				}

			} else {
				$h .= '<td class="text-end analyze-month-value analyze-empty '.$class.'" colspan="12"></td>';

			}

			// Les mois du bureau portent une autre mesure, la carte garde les ventes
			if($monthly !== 'turnover') {
				$h .= '<td class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only">'.$turnover($eItem).'</td>';
			}

		}

		return $h;

	}

	private function getBestProductRow(Item $eItem, string $key, string $role, bool $compare, float $totalTurnover, \Collection $cItemProductMonthly, ?string $monthly, array $hide, \Collection $cItemProductCompare, ?int $year, \Search $search, bool $zoom, ?\Closure $moreTd, ?\Closure $moreCard, bool $exact, ?int $yearCompare = NULL, ?string $variantsQuery = NULL): string {

		$eProduct = $eItem['product'];

		[$detailMore, $beforeMore] = ($moreCard === NULL) ? ['', ''] : $moreCard($eItem);

		$detail = implode(' · ', array_filter([
			$this->getSalesDetail(new \Collection([$eItem]), $exact, in_array('average', $hide) === FALSE),
			$detailMore
		], fn($part) => $part !== ''));

		$h = '<tr'.($role === self::ROW_VARIANT ? ' class="tr-sub"' : '').'>';

			$h .= '<td>';
				$h .= match($role) {
					self::ROW_PRODUCT => $this->getBestProductName($eProduct, $detail, open: $zoom),
					self::ROW_FAMILY => $this->getBestProductName($eProduct, $detail, $variantsQuery === NULL ? '' : $this->getBestProductVariantsToggle($eProduct, $eItem['unit'], $key, $variantsQuery), open: $zoom),
					self::ROW_VARIANT => $this->getBestProductName($eProduct, $detail, muted: TRUE, open: $zoom)
				};
			$h .= '</td>';

			$h .= $this->getProductValues($eItem, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $exact, year: $year);

			if($moreTd !== NULL) {
				$h .= $moreTd($eItem);
			}

			if($compare) {
				$eItemCompare = $cItemProductCompare[$key] ?? new Item();
				$h .= $this->getProductValues($eItemCompare, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $exact, TRUE, $year);
				$h .= $this->getCardBefore($eItem['turnover'], $eItemCompare->empty() ? NULL : $eItemCompare['turnover']);
			} else if($zoom) {
				$h .= '<td class="td-min-content util-table-stack-table-only">';
					if($eProduct['id'] !== NULL) {
						$h .= '<a '.attr('href', $this->getProductUrl($eProduct, $year, $search)).' class="btn btn-only-icon btn-outline-primary">';
							$h .= \Asset::icon('search');
						$h .= '</a>';
					}
				$h .= '</td>';
			}

			if($beforeMore !== '') {
				$h .= '<td class="util-table-compare-before util-table-stack-card-only">'.$beforeMore.'</td>';
			}

			if($zoom and $eProduct['id'] !== NULL) {
				$h .= \main\DesignUi::getCompareOpen($this->getProductUrl($eProduct, $year, $search, $compare ? $yearCompare : NULL));
			}

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Le nom d'un produit dans les tableaux de l'analyse, précédé de sa vignette quand le produit a sa fiche. `$detail`, la
	 * seconde ligne de la carte, et `$after` arrivent rendus et suivent le nom, dans le texte de la vignette : `$after` est le
	 * bouton des variantes d'une famille. `$muted` grise le texte d'une variante et laisse la vignette en enfant direct de la
	 * cellule, où la règle `td > .util-vignette` l'aligne sur la ligne de base des chiffres. `$open` quand le rang s'ouvre au
	 * téléphone, où le nom n'est plus un second lien.
	 */
	private function getBestProductName(\product\Product $eProduct, string $detail = '', string $after = '', bool $muted = FALSE, bool $open = TRUE): string {

		if($eProduct['id'] === NULL) {
			$name = \main\DesignUi::getCompareSubject(encode($eProduct['name']), $detail, $after);
			return $muted ? '<span class="color-muted">'.$name.'</span>' : $name;
		}

		$link = $open ? '<a href="'.\product\ProductUi::url($eProduct).'" class="util-table-row-name">'.encode($eProduct->getName()).'</a>' : \product\ProductUi::link($eProduct);

		return \main\DesignUi::getVignette('span', \product\ProductUi::getVignette($eProduct, '2rem'), '<span'.($muted ? ' class="color-muted"' : '').'>'.\main\DesignUi::getCompareSubject($link, $detail, $after).'</span>');

	}

	private function getBestProductVariantsToggle(\product\Product $eProduct, \product\Unit $eUnit, string $keyFamily, string $variantsQuery): string {

		$count = p("{value} variante", "{value} variantes", $eProduct['variants']);

		$url = \util\HttpUi::setArgument(LIME_REQUEST, 'variants', $keyFamily, FALSE);
		// `product` et non `id` : la route vit sous `/ferme/{id}/…`, où `id` désigne déjà la structure.
		$ajax = \util\HttpUi::setArgument($variantsQuery, 'product', $eProduct['id'], FALSE);
		$ajax = \util\HttpUi::setArgument($ajax, 'unit', $eUnit->empty() ? 0 : $eUnit['id'], FALSE);

		$h = '<a class="btn btn-outline-primary btn-sm util-table-compare-fold analyze-family-expand" '.attr('href', $url).' '.attr('data-ajax', $ajax).' data-ajax-method="get">';
			$h .= $count.' '.\Asset::icon('chevron-down');
		$h .= '</a>';

		// Sans href : `return false` n'arrête que l'action par défaut, pas la propagation, et le
		// délégué de navigation ajax suivrait le lien — un repli local rechargerait tout l'écran.
		$h .= '<a class="btn btn-outline-primary btn-sm util-table-compare-fold analyze-family-collapse" onclick="SellingAnalyzeVariant.collapseFamily(this)">';
			$h .= $count.' '.\Asset::icon('chevron-up');
		$h .= '</a>';

		return $h;

	}

	public function getBestProductVariants(\Collection $cItemVariant, bool $compare, float $totalTurnover, \Collection $cItemProductMonthly, ?string $monthly, array $hide, \Collection $cItemProductCompare, ?int $year, \Search $search, bool $zoom, ?\Closure $moreTd = NULL, ?\Closure $moreCard = NULL, bool $exact = FALSE): string {

		$h = '';

		foreach($cItemVariant as $key => $eItem) {
			$h .= $this->getBestProductRow($eItem, $key, self::ROW_VARIANT, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $cItemProductCompare, $year, $search, $zoom, $moreTd, $moreCard, $exact);
		}

		return $h;

	}

	/**
	 * `$moreTh` et `$moreTd` ajoutent des colonnes au bureau. Au téléphone, `$moreCard` rend ce qu'un rang en garde, sa part de la
	 * seconde ligne et ce qui se lit sous le montant, et `$moreCardTh` nomme les deux dans la tête, où `$title` prend la place de
	 * « Produit » quand la liste est le bloc d'une fiche.
	 */
	public function getBestProductsTable(\Collection $cItemProduct, ?int $year = NULL, \Collection $cItemProductMonthly = new \Collection(), ?string $monthly = NULL, \Collection $cItemProductCompare = new \Collection(), ?int $yearCompare = NULL, ?int $limit = NULL, ?\Search $search = NULL, bool $zoom = TRUE, bool $expand = TRUE, array $hide = [], ?string $moreTh = NULL, ?\Closure $moreTd = NULL, array $moreCardTh = [], ?\Closure $moreCard = NULL, ?string $title = NULL, \Collection $ccItemProductVariant = new \Collection(), ?int $month = NULL, ?string $week = NULL, ?string $variantsUrl = NULL, bool $exact = FALSE): string {

		$search ??= new \Search()->sort(GET('sort'));
		$search->validateSort(['product', 'average', 'turnover', 'quantity'], 'turnover-');

		$cItemProduct->sort($search->buildSort([
			'product' => fn($direction) => [
				'product' => ['name' => $direction]
			]
		]));

		$compare = $cItemProductCompare->notEmpty();
		$totalTurnover = $cItemProduct->sum('turnover');

		$variantsQuery = ($variantsUrl === NULL or $compare) ? NULL : $variantsUrl.'?'.http_build_query(array_filter([
			'year' => $year,
			'month' => $month,
			'week' => $week,
			'monthly' => $monthly,
			'type' => $search->get('type'),
			'total' => $totalTurnover
		], fn($value) => ($value !== NULL and $value !== '')));

		$h = $monthly ? '<div class="util-overflow-lg">' : '<div>';

			$monthlyClass = match($monthly) {
				'turnover' => 'analyze-month-table-5',
				'quantity' => 'analyze-month-table-5',
				'average' => 'analyze-month-table-4',
				NULL => '',
			};

			$h .= '<table class="analyze-values tbody-even util-table-stack util-list-cards util-table-compare'.($compare ? ' util-table-compare-years' : '').($zoom ? ' util-table-compare-open' : '').' util-table-stack-bands '.$monthlyClass.'">';

				$h.= '<thead>';

					$h .= \main\DesignUi::getCompareHead(
						$title === NULL ? s("Produit") : '<h3>'.$title.'</h3>',
						$compare ? s("Ventes {value}", $year) : s("Ventes"),
						implode(', ', [$this->getCardVolume($year, $compare, hasPrice: in_array('average', $hide) === FALSE), ...array_slice($moreCardTh, 0, 1)]),
						$compare ? (string)$yearCompare : ($moreCardTh[1] ?? '')
					);

					if($compare === FALSE) {

						$h .= '<tr>';
							$h .= '<th>'.$search->linkSort('product', s("Produit")).'</th>';

							if($monthly === NULL or $monthly === 'turnover') {
								$h .= '<th class="text-center" colspan="2">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('turnover', s("Ventes"), SORT_DESC);
										if($expand) {
											$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'turnover');
										}
									$h .= '</div>';
								$h .= '</th>';
							}

							if($monthly === NULL or $monthly === 'quantity') {
								$h .= '<th class="text-center" colspan="2">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('quantity', s("Volume"), SORT_DESC);
										if($expand) {
											$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'quantity');
										}
									$h .= '</div>';
								$h .= '</th>';
							}

							if(
								in_array('average', $hide) === FALSE and
								($monthly === NULL or $monthly === 'average')
							) {
								$h .= '<th class="text-end">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('average', s("Prix"), SORT_DESC);
										if($expand) {
											$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'average');
										}
									$h .= '</div>';
								$h .= '</th>';
							}
							if($monthly) {

								for($month = 1; $month <= 12; $month++) {
									$h .= '<th class="text-center">'.\util\DateUi::getMonthName($month, type: 'short').'</th>';
								}
							}

							if($moreTh !== NULL) {
								$h .= $moreTh;
							}

							if($zoom) {
								$h .= '<th></th>';
							}

						$h .= '</tr>';

					} else {

						$h .= '<tr>';
							$h .= '<th rowspan="2">'.$search->linkSort('product', s("Produit")).'</th>';
							$h .= '<th class="text-center" colspan="4">'.$year.'</th>';
							$h .= '<th class="text-center color-muted" colspan="4">'.$yearCompare.'</th>';
						$h .= '</tr>';

						$h .= '<tr>';
							$h .= '<th class="text-end">'.$search->linkSort('turnover', s("Ventes"), SORT_DESC).'</th>';
							$h .= '<th class="text-center" colspan="2">'.$search->linkSort('quantity', s("Volume"), SORT_DESC).'</th>';
							$h .= '<th class="text-end">'.$search->linkSort('average', s("Prix"), SORT_DESC).'</th>';
							$h .= '<th class="text-end color-muted">'.s("Ventes").'</th>';
							$h .= '<th class="text-center color-muted" colspan="2">'.s("Volume").'</th>';
							$h .= '<th class="text-end color-muted">'.s("Prix").'</th>';
						$h .= '</tr>';

					}

				$h .= '</thead>';

				$again = $limit;

				foreach($cItemProduct as $key => $eItem) {

					if($again !== NULL and $again-- === 0) {
						break;
					}

					$eProduct = $eItem['product'];

					if($eProduct['id'] === NULL or $eProduct['variants'] === 0) {

						$h .= '<tbody>';
							$h .= $this->getBestProductRow($eItem, $key, self::ROW_PRODUCT, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $cItemProductCompare, $year, $search, $zoom, $moreTd, $moreCard, $exact, $yearCompare);
						$h .= '</tbody>';

						continue;

					}

					$cItemVariant = $ccItemProductVariant[$key] ?? new \Collection();

					$h .= '<tbody id="analyze-family-'.$key.'" class="analyze-family tbody-group'.($cItemVariant->notEmpty() ? ' analyze-family-open' : '').'">';
						$h .= $this->getBestProductRow($eItem, $key, self::ROW_FAMILY, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $cItemProductCompare, $year, $search, $zoom, $moreTd, $moreCard, $exact, $yearCompare, $variantsQuery);
					$h .= '</tbody>';

					$h .= '<tbody id="analyze-family-'.$key.'-variants" class="tbody-group-sub">';
						$h .= $this->getBestProductVariants($cItemVariant, $compare, $totalTurnover, $cItemProductMonthly, $monthly, $hide, $cItemProductCompare, $year, $search, $zoom, $moreTd, $moreCard, $exact);
					$h .= '</tbody>';

				}

				$stopped = '';

				foreach($cItemProductCompare as $key => $eItemCompare) {
					if($cItemProduct->offsetExists($key) === FALSE) {
						$stopped .= $this->getCardStopped(
							$this->getBestProductName($eItemCompare['product'], open: $zoom),
							$eItemCompare['turnover'],
							($zoom and $eItemCompare['product']['id'] !== NULL) ? $this->getProductUrl($eItemCompare['product'], $yearCompare, $search) : NULL
						);
					}
				}

				if($stopped !== '') {
					$h .= '<tbody class="util-table-stack-card-only">'.$stopped.'</tbody>';
				}

			$h .= '</table>';

		$h .= '</div>';

		if($limit !== NULL and $cItemProduct->count() > $limit) {
			// Un seul enfant pour la grille : la note reste sous son tableau, et ne tombe pas sous le camembert au téléphone
			$h = '<div>'.$h.'<p class="util-annotation">'.p("+ {value} autre produit moins vendu", "+ {value} autres produits moins vendus", $cItemProduct->count() - $limit).'</p></div>';
		}

		return $h;

	}

	protected function getMonthlyQuantity(?string $monthly, \Collection $cItem, string $class = ''): string {

		if($monthly !== NULL and $monthly !== 'quantity') {
			return '';
		}

		$quantity = fn($eItem) => \util\TextUi::number(round($eItem['quantity']), 0);

		$h = '<td class="text-end '.$class.'">';
			$position = 0;
			foreach($cItem as $eItem) {
				$h .= '<div style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
					$h .= $quantity($eItem);
				$h .= '</div>';
			}
		$h .= '</td>';
		$h .= '<td class="'.$class.' pl-0">';
			$position = 0;
			foreach($cItem as $eItem) {
				$h .= '<div style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
					if($eItem['unit']->notEmpty()) {
						$h .= \product\UnitUi::getSingular($eItem['unit'], short: TRUE);
					} else {
						// Une vente sans unité n'en écrit pas : l'espace insécable garde la ligne en face de son volume
						$h .= '&nbsp;';
					}
				$h .= '</div>';
			}
		$h .= '</td>';

		return $h;

	}

	protected function getMonthlyAverage(?string $monthly, \Collection $cItem, string $class = ''): string {

		if($monthly !== NULL and $monthly !== 'average') {
			return '';
		}

		$average = fn($eItem) => ($eItem['average'] !== NULL) ? \util\TextUi::money(round($eItem['average'], 2)) : \util\TextUi::none();

		$h = '<td class="text-end '.$class.'">';
			$position = 0;
			foreach($cItem as $eItem) {
				// En vue mensuelle, un prix absent se centre comme un mois sans valeur et n'a pas d'unité : en fin de cellule, le tiret
				// se lirait comme le signe du prix de janvier
				$absent = ($monthly !== NULL and $eItem['average'] === NULL);
				$h .= '<div'.($absent ? ' class="text-center"' : '').' style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
					$h .= $average($eItem);
					if($monthly and $absent === FALSE) {
						$h .= \product\UnitUi::getBy($eItem['unit'], short: TRUE);
					}
				$h .= '</div>';
			}
		$h .= '</td>';

		return $h;

	}

	public function getBestProductsPie(\Collection $cItemProduct): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition des ventes par produit"),
			$cItemProduct,
			'turnover',
			fn($eItemProduct) => $eItemProduct['product']->getName().($eItemProduct['unit']->notEmpty() ? ' ('.$eItemProduct['unit']['singular'].')' : '')
		);

	}

	protected function getBestPlantsTable(\Collection $cPlant, int $year, \Collection $cccItemPlantMonthly = new \Collection(), ?string $monthly = NULL, \Collection $cPlantCompare = new \Collection(), ?int $yearCompare = NULL, ?\Search $search = NULL, bool $zoom = TRUE): string {

		$search ??= new \Search()->sort(GET('sort'));
		$search->validateSort(['plant', 'turnover', 'quantity', 'average'], 'turnover-');

		$cPlant->sort($search->buildSort([
			'plant' => fn($direction) => [
				'name' => $direction
			]
		]));

		$compare = $cPlantCompare->notEmpty();
		$globalTurnover = $cPlant->sum('turnover');

		$h = $monthly ? '<div class="util-overflow-lg">' : '<div>';

			$monthlyClass = match($monthly) {
				'turnover' => 'analyze-month-table-5',
				'quantity' => 'analyze-month-table-5',
				'average' => 'analyze-month-table-4',
				NULL => '',
			};

			$h .= '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($compare ? ' util-table-compare-years' : '').($zoom ? ' util-table-compare-open' : '').' util-table-stack-bands '.$monthlyClass.'">';

				$h .= '<thead>';

					$h .= \main\DesignUi::getCompareHead(
						s("Espèce"),
						$compare ? s("Ventes {value}", $year) : s("Ventes"),
						$this->getCardVolume($year, $compare, hasPrice: FALSE),
						$compare ? (string)$yearCompare : ''
					);

					if($compare === FALSE) {

						$h .= '<tr>';
							$h .= '<th>'.$search->linkSort('plant', s("Espèce")).'</th>';

							if($monthly === NULL or $monthly === 'turnover') {
								$h .= '<th class="text-center" colspan="2">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('turnover', s("Ventes"), SORT_DESC);
										$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'turnover');
									$h .= '</div>';
								$h .= '</th>';
							}

							if($monthly === NULL or $monthly === 'quantity') {
								$h .= '<th class="text-center" colspan="2">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('quantity', s("Volume"), SORT_DESC);
										$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'quantity');
									$h .= '</div>';
								$h .= '</th>';
							}

							if($monthly === NULL or $monthly === 'average') {
								$h .= '<th class="text-end">';
									$h .= '<div class="analyze-month-th">';
										$h .= $search->linkSort('average', s("Prix"), SORT_DESC);
										$h .= new \main\ChartUi()->getMonthlyLink($monthly, 'average');
									$h .= '</div>';
								$h .= '</th>';
							}

							if($monthly) {
								for($month = 1; $month <= 12; $month++) {
									$h .= '<th class="text-center">'.\util\DateUi::getMonthName($month, type: 'short').'</th>';
								}
							}

							$h .= '<th></th>';
						$h .= '</tr>';

					} else {

						$h .= '<tr>';
							$h .= '<th rowspan="2">'.$search->linkSort('plant', s("Espèce")).'</th>';
							$h .= '<th class="text-center" colspan="4">'.$year.'</th>';
							$h .= '<th class="text-center color-muted" colspan="4">'.$yearCompare.'</th>';
						$h .= '</tr>';

						$h .= '<tr>';
							$h .= '<th class="text-end">'.$search->linkSort('turnover', s("Ventes"), SORT_DESC).'</th>';
							$h .= '<th class="text-center" colspan="2">'.$search->linkSort('quantity', s("Volume"), SORT_DESC).'</th>';
							$h .= '<th class="text-end">'.$search->linkSort('average', s("Prix"), SORT_DESC).'</th>';
							$h .= '<th class="text-end color-muted">'.s("Ventes").'</th>';
							$h .= '<th class="text-center color-muted" colspan="2">'.s("Volume").'</th>';
							$h .= '<th class="text-end color-muted">'.s("Prix").'</th>';
						$h .= '</tr>';

					}

				$h .= '</thead>';

				$displayItem = function(\plant\Plant $ePlant, \Collection $cItem, bool $before = FALSE) use($compare, $globalTurnover, $cccItemPlantMonthly, $monthly, $year) {

					// La carte du téléphone ne garde de ces colonnes que les ventes de l'année
					$class = 'util-table-stack-table-only'.($before ? ' color-muted' : '');

					if($cItem->empty()) {
						$h = '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
						$h .= '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
						$h .= '<td class="pl-0 '.$class.'"></td>';
						$h .= '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
						return $h;
					}

					$itemTurnover = $cItem->sum('turnover');

					$turnover = fn(float $value) => \util\TextUi::money($value, precision: 0);
					$quantity = fn($eItem) => \util\TextUi::number(round($eItem['quantity']), 0);
					$average = fn($eItem) => \util\TextUi::money(round($eItem['average'], 2));

					$h = '';

					if($monthly === NULL or $monthly === 'turnover') {
						$h .= '<td class="text-end '.($before ? $class : 'util-table-stack-action util-table-stack-action-text').'">';
							$h .= $turnover($itemTurnover);
						$h .= '</td>';
						if($compare === FALSE) {
							$h .= '<td class="util-annotation '.$class.'">';
								if($globalTurnover > 0) {
									$h .= \util\TextUi::pc($itemTurnover / $globalTurnover * 100, 0);
								}
							$h .= '</td>';
						}
					}

					$h .= $this->getMonthlyQuantity($monthly, $cItem, $class);
					$h .= $this->getMonthlyAverage($monthly, $cItem, $class);

					if($monthly) {

						for($month = 1; $month <= 12; $month++) {

							$cItemMonthly = $cccItemPlantMonthly[$ePlant['id']][$month] ?? new \Collection();

							// Un mois sans valeur centre son tiret comme l'en-tête de son mois : en fin de cellule, le tiret se lirait comme le
							// signe du nombre suivant
							$h .= '<td class="'.($cItemMonthly->empty() ? 'text-center' : 'text-end').' analyze-month-value '.$class.'">';

								if($cItemMonthly->empty()) {
									$h .= $this->getMonthNone($year, $month);
								} else {

									switch($monthly) {

										case 'turnover' :
											$h .= $turnover($cItemMonthly->sum('turnover'));
											break;

										case 'quantity' :
										case 'average' :

											$position = 0;

											foreach($cItem as $eItem) {

												$eItemMonthly = $cItemMonthly[$eItem['unit']->empty() ? 0 : $eItem['unit']['id']] ?? new Item();

												$absent = ($eItemMonthly->empty() or $eItemMonthly[$monthly] === NULL);

												$h .= '<div'.($absent ? ' class="text-center"' : '').' style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
													if($absent) {
														$h .= $this->getMonthNone($year, $month);
													} else {
														$h .= match($monthly) {
															'quantity' => $quantity($eItemMonthly),
															'average' => $average($eItemMonthly)
														};
													}
												$h .= '</div>';

											}

											break;

									}

								}

							$h .= '</td>';

						}

						// Les mois du bureau portent une autre mesure, la carte garde les ventes
						if($monthly !== 'turnover') {
							$h .= '<td class="util-table-stack-action util-table-stack-action-text util-table-stack-card-only">'.$turnover($itemTurnover).'</td>';
						}

					}

					return $h;

				};

				$getName = fn(\plant\Plant $ePlant, string $detail = '') => \main\DesignUi::getVignette(
					'span',
					\plant\PlantUi::getVignette($ePlant, '2rem'),
					'<span>'.\main\DesignUi::getCompareSubject($zoom ? '<a href="'.\plant\PlantUi::url($ePlant).'" class="util-table-row-name">'.encode($ePlant['name']).'</a>' : \plant\PlantUi::link($ePlant), $detail).'</span>'
				);

				$h .= '<tbody>';

					foreach($cPlant as $key => $ePlant) {

						$h .= '<tr>';
							$h .= '<td>'.$getName($ePlant, $this->getSalesDetail($ePlant['cItem'])).'</td>';

							$h .= $displayItem($ePlant, $ePlant['cItem']);

							if($compare) {
								$hasBefore = $cPlantCompare->offsetExists($key);
								$h .= $displayItem($ePlant, $hasBefore ? $cPlantCompare[$key]['cItem'] : new \Collection(), TRUE);
								$h .= $this->getCardBefore($ePlant['turnover'], $hasBefore ? $cPlantCompare[$key]['turnover'] : NULL);
							} else {
								$h .= '<td class="td-min-content util-table-stack-table-only">';
									if($zoom) {
										$h .= '<a '.attr('href', $this->getPlantUrl($ePlant, $year, $search)).' class="btn btn-only-icon btn-outline-primary">';
											$h .= \Asset::icon('search');
										$h .= '</a>';
									}
								$h .= '</td>';
							}

							if($zoom) {
								$h .= \main\DesignUi::getCompareOpen($this->getPlantUrl($ePlant, $year, $search, $compare ? $yearCompare : NULL));
							}

						$h .= '</tr>';

					}

				$h .= '</tbody>';

				$stopped = '';

				foreach($cPlantCompare as $key => $ePlantCompare) {
					if($cPlant->offsetExists($key) === FALSE) {
						$stopped .= $this->getCardStopped($getName($ePlantCompare), $ePlantCompare['turnover'], $zoom ? $this->getPlantUrl($ePlantCompare, $yearCompare, $search) : NULL);
					}
				}

				if($stopped !== '') {
					$h .= '<tbody class="util-table-stack-card-only">'.$stopped.'</tbody>';
				}

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	protected function getBestCategoriesTable(\Collection $cItemCategory, int $year, \Collection $cItemCategoryCompare = new \Collection(), ?int $yearCompare = NULL, ?\Search $search = NULL): string {

		$search ??= new \Search()->sort(GET('sort'));
		$search->validateSort(['category', 'turnover'], 'turnover-');

		$cItemCategory->sort($search->buildSort([
			'category' => fn($direction) => [
				'position' => $direction
			]
		]));

		$compare = ($yearCompare !== NULL);
		$globalTurnover = $cItemCategory->sum('turnover');

		$displayItem = function(\Collection $cItem, bool $before = FALSE) use($compare, $globalTurnover) {

			// La carte du téléphone ne garde de ces colonnes que les ventes de l'année
			$class = 'util-table-stack-table-only'.($before ? ' color-muted' : '');

			$lines = function(\Closure $value) use($cItem) {
				$h = '';
				$position = 0;
				foreach($cItem as $eItem) {
					$h .= '<div style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">'.$value($eItem).'</div>';
				}
				return $h;
			};

			$itemTurnover = $cItem->sum('turnover');

			$h = '<td class="text-end '.($before ? $class : 'util-table-stack-action util-table-stack-action-text').'">';
				$h .= $cItem->empty() ? \util\TextUi::none() : \util\TextUi::money($itemTurnover, precision: 0);
			$h .= '</td>';

			if($compare === FALSE) {
				$h .= '<td class="'.$class.'">';
					if($globalTurnover > 0) {
						$h .= '<div class="util-annotation">'.\util\TextUi::pc($itemTurnover / $globalTurnover * 100, 0).'</div>';
					}
				$h .= '</td>';
			}

			$h .= '<td class="text-end '.$class.'">';
				$h .= $cItem->empty() ? \util\TextUi::none() : $lines(fn($eItem) => \util\TextUi::number(round($eItem['quantity']), 0).($eItem['unit']->notEmpty() ? ' '.\product\UnitUi::getSingular($eItem['unit'], short: TRUE) : ''));
			$h .= '</td>';

			$h .= '<td class="text-end '.$class.'">';
				$h .= $cItem->empty() ? \util\TextUi::none() : $lines(fn($eItem) => ($eItem['average'] !== NULL) ? \util\TextUi::money(round($eItem['average'], 2)) : \util\TextUi::none());
			$h .= '</td>';

			return $h;

		};

		$getName = function(\product\Category $eCategory, string $detail = ''): string {

			if($eCategory->empty()) {
				return \main\DesignUi::getCompareSubject('<i>'.s("Sans catégorie").'</i>', $detail);
			}

			return \main\DesignUi::getVignette('span', \product\CategoryUi::getVignette($eCategory, '2rem'), '<span>'.\main\DesignUi::getCompareSubject(encode($eCategory['name']), $detail).'</span>');

		};

		$h = '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($compare ? ' util-table-compare-years' : '').'">';

			$h .= '<thead>';
				$h .= \main\DesignUi::getCompareHead(
					s("Catégorie"),
					$compare ? s("Ventes {value}", $year) : s("Ventes"),
					$this->getCardVolume($year, $compare, hasPrice: FALSE),
					$compare ? (string)$yearCompare : ''
				);
				$h .= '<tr>';
					$h .= '<th>'.$search->linkSort('category', s("Catégorie")).'</th>';
					$h .= '<th class="text-end">'.$search->linkSort('turnover', $compare ? s("Ventes {value}", $year) : s("Ventes"), SORT_DESC).'</th>';
					if($compare === FALSE) {
						$h .= '<th></th>';
					}
					$h .= '<th class="text-end">'.($compare ? s("Volume {value}", $year) : s("Volume")).'</th>';
					$h .= '<th class="text-end">'.($compare ? s("Prix {value}", $year) : s("Prix")).'</th>';
					if($compare) {
						$h .= '<th class="text-end color-muted">'.s("Ventes {value}", $yearCompare).'</th>';
						$h .= '<th class="text-end color-muted">'.s("Volume {value}", $yearCompare).'</th>';
						$h .= '<th class="text-end color-muted">'.s("Prix {value}", $yearCompare).'</th>';
					}
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cItemCategory as $key => $eItemCategory) {

					$h .= '<tr>';
						$h .= '<td>'.$getName($eItemCategory['category'], $this->getSalesDetail($eItemCategory['cItem'])).'</td>';

						$h .= $displayItem($eItemCategory['cItem']);

						if($compare) {
							$hasBefore = $cItemCategoryCompare->offsetExists($key);
							$h .= $displayItem($hasBefore ? $cItemCategoryCompare[$key]['cItem'] : new \Collection(), TRUE);
							$h .= $this->getCardBefore($eItemCategory['turnover'], $hasBefore ? $cItemCategoryCompare[$key]['turnover'] : NULL);
						}

					$h .= '</tr>';

				}

			$h .= '</tbody>';

			$stopped = '';

			foreach($cItemCategoryCompare as $key => $eItemCategoryCompare) {
				if($cItemCategory->offsetExists($key) === FALSE) {
					$stopped .= $this->getCardStopped($getName($eItemCategoryCompare['category']), $eItemCategoryCompare['turnover'], NULL);
				}
			}

			if($stopped !== '') {
				$h .= '<tbody class="util-table-stack-card-only">'.$stopped.'</tbody>';
			}

		$h .= '</table>';

		return $h;

	}

	public function getBestCategoriesPie(\Collection $cItemCategory): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition des ventes"),
			$cItemCategory,
			'turnover',
			fn($eItemCategory) => $eItemCategory['category']->empty() ? s("Sans catégorie") : $eItemCategory['category']['name']
		);

	}

	public function getBestPlantsPie(\Collection $cPlant): string {

		return new \main\ChartUi()->buildPie(
			s("Répartition des ventes"),
			$cPlant,
			'turnover',
			fn($ePlant) => $ePlant['name']
		);

	}

	public function getCustomer(Customer $e, int $year, \Collection $cSaleTurnover, \Collection $cItemProduct, \Collection $cItemMonth, \Collection $cItemMonthBefore, \Collection $cItemWeek, \Collection $cItemWeekBefore): \Panel {

		$h = $this->getCustomerTurnover($cSaleTurnover, $year, $e);

		$h .= \main\DesignUi::getTitle(
			'h3',
			s("Produits les plus vendus"),
			'<div>'.($cItemProduct->contains(fn($eItemProduct) => $eItemProduct['containsComposition'] or $eItemProduct['containsIngredient']) ? SaleUi::getCompositionSwitch($e['structure'], 'btn-outline-primary').' ' : '').'</div>'
		);
		$h .= '<div class="analyze-chart-table">';
			$h .= $this->getBestProductsTable($cItemProduct, $year, limit: 30, expand: FALSE);
			$h .= $this->getBestProductsPie($cItemProduct);
		$h .= '</div>';

		$h .= '<h3>'.s("Synthèse mensuelle").'</h3>';
		$h .= '<div class="analyze-chart-table analyze-chart-table-lead">';
			$h .= $this->getPeriodMonthTable($cItemMonth, $e, year: $year, cItemMonthCompare: $cItemMonthBefore, yearCompare: $year - 1);
			if($cItemMonthBefore->notEmpty()) {
				$h .= $this->getDoublePeriodMonthChart('turnover', $cItemMonth, $year, $cItemMonthBefore, $year - 1);
			} else {
				$h .= $this->getPeriodMonthChart('turnover', $cItemMonth);
			}
		$h .= '</div>';

		$h .= '<br/>';

		$h .= '<h3>'.s("Synthèse hebdomadaire").'</h3>';;
		if($cItemMonthBefore->notEmpty()) {
			$h .= $this->getDoublePeriodWeekChart('turnover', $cItemWeek, $year, $cItemWeekBefore, $year - 1);
		} else {
			$h .= $this->getPeriodWeekChart('turnover', $cItemWeek);
		}

		return new \Panel(
			id: 'panel-customer-analyze',
			title: s("{value} en {year}", ['value' => encode($e['name']), 'year' => $year]),
			body: $h,
		);

	}

	// Les tuiles du panneau d'analyse d'un client, une par année vendue : la fiche du client les résume par son pied (getRecordFoot()).
	public function getCustomerTurnover(\Collection $cSaleTurnover, int $year, Customer $eCustomer): string {

		// Une seule tuile, déjà affichée, ne mène nulle part
		if($cSaleTurnover->count() === 1 and $cSaleTurnover->first()['year'] === $year) {
			return '';
		}

		$figures = [];

		foreach($cSaleTurnover as $eSaleTurnover) {
			$figures[] = \main\DesignUi::getFigure(
				\util\TextUi::money($eSaleTurnover['turnover'], precision: 0),
				(string)$eSaleTurnover['year'],
				tone: ($eSaleTurnover['year'] === $year) ? 'selected' : '',
				labelTop: TRUE,
				attributes: ['data-ajax' => '/selling/customer:analyze?id='.$eCustomer['id'].'&year='.$eSaleTurnover['year'], 'data-ajax-method' => 'get']
			);
		}

		return \main\DesignUi::getFigures($figures, layout: 'overflow');

	}

	public function getPlantSales(\structure\Structure $eStructure, \plant\Plant $e, bool $switchComposition, int $year, int $yearCompare, \Collection $cItemTurnover, \Collection $cItemTurnoverCompare, \Collection $cItemVolume, \Collection $cItemVolumeCompare, \Collection $cItemYear, \Collection $cItemCustomer, \Collection $cItemType, \Collection $cItemMonth, \Collection $cItemMonthBefore, \Collection $cItemWeek, $cItemWeekBefore, \Search $search): \Panel {

		$h = '';

		$h .= $this->getSearch($eStructure, $search);

		if($cItemYear->notEmpty()) {

			$h .= $this->getPlantTurnover($cItemYear, $year, $e, $search);

			if($cItemCustomer->offsetExists($year)) {

				$h .= $this->getVolumesTable($cItemVolume, $cItemVolumeCompare, $year, $yearCompare);

				if($e['structure']->canPersonalData()) {

					$h .= $this->getBlockTitle(s("Ventes par client"));
					$h .= '<div class="analyze-chart-table">';
						$h .= $this->getBestCustomersPie($cItemCustomer, $year);
						$h .= $this->getBestCustomersByItemTable($cItemCustomer, $search->isFiltered('type') ? new \Collection() : $cItemType, $year, $yearCompare, limit: 10);
					$h .= '</div>';

					$h .= '<br/>';

				}

				if($cItemTurnover->count() > 1) {

					$h .= $this->getBlockTitle(s("Ventes par produit"));
					$h .= '<div class="analyze-chart-table">';
						$h .= $this->getBestProductsPie($cItemTurnover);
						$h .= $this->getBestProductsByPlantTable($cItemTurnover, $cItemTurnoverCompare, $year, $yearCompare);
					$h .= '</div>';

					$h .= '<br/>';

				}

				$h .= '<h3>'.s("Synthèse mensuelle").'</h3>';
				$h .= '<div class="analyze-chart-table analyze-chart-table-lead">';
					$h .= $this->getPeriodMonthTable($cItemMonth, $e, year: $year, cItemMonthCompare: $cItemMonthBefore, yearCompare: $yearCompare);
					if($cItemMonthBefore->notEmpty()) {
						$h .= $this->getDoublePeriodMonthChart('turnover', $cItemMonth, $year, $cItemMonthBefore, $yearCompare);
					} else {
						$h .= $this->getPeriodMonthChart('turnover', $cItemMonth);
					}
				$h .= '</div>';

				$h .= '<br/>';

				$h .= '<h3>'.s("Synthèse hebdomadaire").'</h3>';
				if($cItemMonthBefore->notEmpty()) {
					$h .= $this->getDoublePeriodWeekChart('turnover', $cItemWeek, $year, $cItemWeekBefore, $yearCompare);
				} else {
					$h .= $this->getPeriodWeekChart('turnover', $cItemWeek);
				}

			} else {
				$h .= '<p class="util-empty">';
					$h .= s("Il n'y a aucune vente pour ce produit en {value}.", $year);
				$h .= '</p>';
			}

		} else {

			$h .= '<p class="util-empty">';
				$h .= s("Vous n'avez encore jamais vendu la production de cette plante.");
			$h .= '</p>';

		}

		$title = s("{value} en {year}", ['value' => encode($e['name']), 'year' => $year]);
		$product = \main\DesignUi::getVignette('h2', \plant\PlantUi::getVignette($e, '3rem'), '<span>'.$title.'</span>', 'panel-title');

		$gestures = '<div>';
			$gestures .= '<a '.attr('onclick', 'Lime.Search.toggle("#analyze-selling-search-'.LIME_TIME.'")').' class="btn btn-outline-primary">';
				$gestures .= \Asset::icon('search').' '.s("Filtrer");
			$gestures .= '</a>';

			if($switchComposition) {
				$gestures .= ' '.SaleUi::getCompositionSwitch($e['structure'], 'btn-outline-primary');
			}
		$gestures .= '</div>';

		$header = \main\DesignUi::getTitle(NULL, $product, $gestures, 'mb-0', nowrap: TRUE);

		return new \Panel(
			id: 'panel-plant-analyze',
			documentTitle: $title,
			body: $h,
			header: '<h4>'.s("ESPÈCE CULTIVÉE").'</h4>'.$header,
		);

	}

	public function getPlantTurnover(\Collection $cItemYear, ?int $year, ?\plant\Plant $ePlantLink, \Search $search = new \Search()): string {

		// Une seule tuile, déjà affichée, ne mène nulle part
		if($cItemYear->count() === 1 and $cItemYear->first()['year'] === $year) {
			return '';
		}

		$figures = [];

		foreach($cItemYear as $eItemYear) {
			$figures[] = \main\DesignUi::getFigure(
				\util\TextUi::money($eItemYear['turnover'], precision: 0),
				(string)$eItemYear['year'],
				'/selling/plant:analyze?structure='.\structure\Structure::getConnected()['id'].'&id='.$ePlantLink['id'].'&year='.$eItemYear['year'].($search->get('type') ? '&type='.$search->get('type') : ''),
				($eItemYear['year'] === $year) ? 'selected' : '',
				labelTop: TRUE,
				sublabel: ($eItemYear['share'] === NULL) ? '' : s("{value} des ventes", \util\TextUi::pc($eItemYear['share'], 0)),
				attributes: ['data-ajax-method' => 'get']
			);
		}

		return \main\DesignUi::getFigures($figures, layout: 'overflow');

	}

	public function getProduct(\product\Product $e, bool $switchComposition, int $year, int $yearCompare, \Collection $cItemVolume, \Collection $cItemVolumeCompare, \Collection $cItemYear, \Collection $cItemUnit, \product\Unit $eUnitSelected, \Collection $ccItemCustomer, \Collection $cItemType, \Collection $cItemMonth, \Collection $cItemMonthBefore, \Collection $cItemWeek, \Collection $cItemWeekBefore, \Search $search = new \Search(), \Collection $cItemVariant = new \Collection()): \Panel {

		$h = '';

		if($e['variantOf']->notEmpty()) {

			$h .= \main\DesignUi::getCallout(
				'info',
				s("Ces chiffres sont ceux de cette seule variante. <link>Voir les ventes de {principal}</link>", [
					'principal' => encode($e['variantOf']['name']),
					'link' => '<a href="/selling/product:analyze?id='.$e['variantOf']['id'].'&year='.$year.'">'
				]),
				'mb-1'
			);

		}

		$h .= $this->getSearch($e['structure'], $search);

		if($cItemYear->notEmpty()) {

			$h .= $this->getProductYear($cItemYear, $year, $e, $search);

			if($cItemUnit->count() > 1) {

				$h .= '<div class="tabs-item mb-2">';

					foreach($cItemUnit as $eItemUnit) {

						$eUnit = $eItemUnit['unit'];

						$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'unit', $eUnit->empty() ? '' : $eUnit['id'])).' class="tab-item '.($eUnit->is($eUnitSelected) ? 'selected' : '').'">';
							if($eUnit->empty()) {
								$h .= s("Sans unité");
							} else {
								$h .= mb_ucfirst(\product\UnitUi::getSingular($eUnit));
							}
						$h .= '</a>';

					}

				$h .= '</div>';
			}

			if($ccItemCustomer->offsetExists($year)) {

				$h .= $this->getVolumesTable($cItemVolume, $cItemVolumeCompare, $year, $yearCompare);

				if($cItemVariant->notEmpty()) {

					$h .= $this->getBlockTitle(s("Ventes par variante"));
					$h .= '<div class="'.($cItemVariant->count() > 1 ? 'analyze-chart-table' : '').'">';
						if($cItemVariant->count() > 1) {
							$h .= $this->getBestProductsPie($cItemVariant);
						}
						$h .= $this->getBestProductsTable($cItemVariant, $year, search: new \Search()->sort('turnover-'), expand: FALSE, hide: ['average'], title: s("Ventes par variante"));
					$h .= '</div>';

					$h .= '<br/>';

				}

				if($e['structure']->canPersonalData()) {

					$h .= $this->getBlockTitle(s("Ventes par client"));
					$h .= '<div class="analyze-chart-table">';
						$h .= $this->getBestCustomersPie($ccItemCustomer, $year);
						$h .= $this->getBestCustomersByItemTable($ccItemCustomer, $search->isFiltered('type') ? new \Collection() : $cItemType, $year, $yearCompare, hasVolume: TRUE, eUnit: $eUnitSelected, limit: 10);
					$h .= '</div>';

				}

				$h .= '<h3>'.s("Synthèse mensuelle").'</h3>';
				$h .= '<div class="analyze-chart-table analyze-chart-table-lead">';
					$h .= $this->getPeriodMonthTable($cItemMonth, $e, year: $year, eUnit: $eUnitSelected, cItemMonthCompare: $cItemMonthBefore, yearCompare: $yearCompare);
					if($cItemMonthBefore->notEmpty()) {
						$h .= $this->getDoublePeriodMonthChart($e['structure']->getView('viewAnalyzeChart'), $cItemMonth, $year, $cItemMonthBefore, $yearCompare, $e['structure']);
					} else {
						$h .= $this->getPeriodMonthChart($e['structure']->getView('viewAnalyzeChart'), $cItemMonth, $e['structure']);
					}
				$h .= '</div>';

				$h .= '<br/>';

				$h .= '<h3>'.s("Synthèse hebdomadaire").'</h3>';
				if($cItemMonthBefore->notEmpty()) {
					$h .= $this->getDoublePeriodWeekChart($e['structure']->getView('viewAnalyzeChart'), $cItemWeek, $year, $cItemWeekBefore, $yearCompare, $e['structure']);
				} else {
					$h .= $this->getPeriodWeekChart($e['structure']->getView('viewAnalyzeChart'), $cItemWeek);
				}

			} else {
				$h .= '<p class="util-empty">';
					$h .= s("Aucune transaction n'a été trouvée en {value}.", $year);
				$h .= '</p>';
			}

		} else {

			$h .= '<p class="util-empty">';
				$h .= s("Aucune transaction n'a été trouvée.");
			$h .= '</p>';

		}

		$title = s("{value} en {year}", ['value' => encode($e['name']), 'year' => $year]);
		$name = $title;
		if($e['status'] === \product\Product::DELETED) {
			$name .= ' <span class="badge badge-neutral">'.\Asset::icon('x-circle-fill').' '.s("Supprimé").'</span>';
		}
		$product = \main\DesignUi::getVignette('h2', \product\ProductUi::getVignette($e, '3rem'), '<span>'.$name.'</span>', 'panel-title');

		$gestures = '<div>';
			$gestures .= '<a '.attr('onclick', 'Lime.Search.toggle("#analyze-selling-search-'.LIME_TIME.'")').' class="btn btn-outline-primary">';
				$gestures .= \Asset::icon('search').' '.s("Filtrer");
			$gestures .= '</a>';

			if($switchComposition) {
				$gestures .= ' '.SaleUi::getCompositionSwitch($e['structure'], 'btn-outline-primary');
			}
		$gestures .= '</div>';

		$header = \main\DesignUi::getTitle(NULL, $product, $gestures, 'mb-0', nowrap: TRUE);

		return new \Panel(
			id: 'panel-product-analyze',
			documentTitle: $title,
			body: $h,
			header: '<h4>'.s("PRODUIT").'</h4>'.$header,
		);

	}

	public function getProductYear(\Collection $cItemYear, ?int $year, ?\product\Product $eProductLink, \Search $search = new \Search()): string {

		// Une seule tuile, déjà affichée, ne mène nulle part
		if($cItemYear->count() === 1 and $cItemYear->first()['year'] === $year) {
			return '';
		}

		$figures = [];

		foreach($cItemYear as $eItemYear) {
			$figures[] = \main\DesignUi::getFigure(
				\util\TextUi::money($eItemYear['turnover'], precision: 0),
				(string)$eItemYear['year'],
				'/selling/product:analyze?id='.$eProductLink['id'].'&year='.$eItemYear['year'].($search->get('type') ? '&type='.$search->get('type') : ''),
				tone: ($eItemYear['year'] === $year) ? 'selected' : '',
				labelTop: TRUE,
				sublabel: ($eItemYear['share'] === NULL) ? '' : s("{value} des ventes", \util\TextUi::pc($eItemYear['share'], 0))
			);
		}

		return \main\DesignUi::getFigures($figures, layout: 'overflow');

	}

	/**
	 * Le pied de la fiche d'un produit ou d'un client : le chiffre d'affaires de l'année en cours, ou de la dernière
	 * vendue, suivi de sa part des ventes quand la fiche la donne, puis une barre pour chacune des cinq années de
	 * getRecordFootYears(). Chaque année vendue mène à l'analyse de la fiche sur cette année, celle en avant en teinte
	 * pleine. Quand une seule de ces cinq années est vendue, il n'y a rien à comparer : le pied n'a pas de barres, et
	 * son chiffre d'affaires mène à l'analyse.
	 *
	 * @param \Collection $cElement Les années vendues, de la plus récente à la plus ancienne, chacune avec year et turnover,
	 * et share quand $share est vrai.
	 * @param \Closure $url fn(int $year): string, l'adresse de l'analyse de la fiche sur cette année.
	 */
	public static function getRecordFoot(\Collection $cElement, \Closure $url, bool $share): string {

		$byYear = [];

		foreach($cElement as $eElement) {
			$byYear[$eElement['year']] = $eElement;
		}

		$current = \Clock::year();

		$years = self::getRecordFootYears($cElement->first()['year'], $current);

		$eElementLead = $byYear[$current] ?? $cElement->first();

		$eElementBest = $eElementLead;

		foreach($years as $year) {
			if(isset($byYear[$year]) and $byYear[$year]['turnover'] > $eElementBest['turnover']) {
				$eElementBest = $byYear[$year];
			}
		}

		$max = max($eElementBest['turnover'], 0);

		$bars = '';
		$axis = '';

		// L'intitulé sur sa ligne, puis le chiffre d'affaires suivi de sa part des ventes (util-record-foot-narrow).
		$heading = function(\Element $eElement, ?string $link = NULL) use($share): string {

			$turnover = \util\TextUi::money($eElement['turnover'], precision: 0);

			$h = '<span class="util-record-label">'.s("Ventes en {year}", ['year' => $eElement['year']]).'</span>';
			$h .= '<span class="util-annotation">';
				$h .= '<span class="util-record-lead">'.($link === NULL ? $turnover : '<a href="'.encode($link).'">'.$turnover.'</a>').'</span>';
				if($share and $eElement['share'] !== NULL) {
					$h .= ' '.s("{value} des ventes", \util\TextUi::pc($eElement['share'], 0));
				}
			$h .= '</span>';

			return $h;

		};

		if(count(array_intersect($years, array_keys($byYear))) === 1) {
			return '<div class="util-record-foot">'.$heading($eElementLead, $url($eElementLead['year'])).'</div>';
		}

		foreach($years as $year) {

			if(isset($byYear[$year])) {

				$eElement = $byYear[$year];
				$bar = ($max > 0) ? round(max($eElement['turnover'], 0) / $max, 3) : 0;

				// L'en-tête du pied pour cette année, que le survol de la barre pose à la place de celui de l'année en avant (recordFoot.js).
				$bars .= '<a '.attrs([
					'href' => $url($year),
					'class' => ($year === $eElementLead['year']) ? 'util-bars-selected' : NULL,
					'style' => '--bar: '.$bar
				]).'><template>'.$heading($eElement).'</template></a>';

			} else {
				$bars .= '<span></span>';
			}

			$axis .= '<span>'.$year.'</span>';

		}

		\Asset::js('selling', 'recordFoot.js');

		$h = '<div class="util-record-foot selling-record-foot">';
			$h .= $heading($eElementLead);
			$h .= '<div>';
				if($eElementBest['year'] !== $eElementLead['year'] and $max > 0) {
					$h .= '<div class="util-bars-max">'.\util\TextUi::money($max, precision: 0).'</div>';
				}
				$h .= '<div class="util-bars util-bars-thin color-secondary" style="--bars: '.count($years).'; --bars-height: var(--space-xxl)">'.$bars.'</div>';
				$h .= '<div class="util-bars-axis" style="--bars: '.count($years).'">'.$axis.'</div>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les cinq années du pied de la fiche d'un produit ou d'un client, qui finissent à l'année en cours, ou à la
	 * dernière vendue quand elle est plus récente (une vente livrée l'an prochain) ou plus ancienne que ces cinq années
	 * (un produit qui ne se vend plus, un client qui n'achète plus).
	 *
	 * @return int[]
	 */
	public static function getRecordFootYears(int $newest, int $current): array {

		$last = ($newest >= $current - 4) ? max($newest, $current) : $newest;

		return range($last - 4, $last);

	}

	public function getSearch(\structure\Structure $eStructure, \Search $search): string {

		$h = '<div id="analyze-selling-search-'.LIME_TIME.'" class="util-block-search '.($search->empty() ? 'hide' : '').'">';

			$h .= \Asset::icon('search');

			$private = s("Clients {value}", '<span class="badge badge-private">'.s("Particuliers").'</span>');
			$pro = s("Clients {value}", '<span class="badge badge-pro">'.s("Professionnels").'</span>');

			$h .= '<a class="btn btn-lg btn-outline-primary dropdown-toggle ml-1" data-dropdown="bottom-start" data-dropdown-hover="true">';
				$h .= match($search->get('type')) {
					Customer::PRIVATE => $private,
					Customer::PRO => $pro,
					default => s("Clients")
				};
			$h .= '</a>';
			$h .= '<div class="dropdown-list">';
				if($search->get('type') !== NULL) {
					$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'type', NULL)).' class="dropdown-item">'.s("Tous les clients").'</a>';
				}
				$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'type', Customer::PRIVATE)).' class="dropdown-item">'.$private.'</a>';
				$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'type', Customer::PRO)).' class="dropdown-item">'.$pro.'</a>';
			$h .= '</div>';

			if($eStructure->conf(\structure\Feature::class)['hasPurchases']) {

				$h .= '<a class="btn btn-lg btn-outline-primary dropdown-toggle ml-1" data-dropdown="bottom-start" data-dropdown-hover="true">';
					$h .= match($search->get('transaction')) {
						'sale' => s("Ventes"),
						'purchase' => s("Achats"),
						default => s("Transactions")
					};
				$h .= '</a>';
				$h .= '<div class="dropdown-list">';
					if($search->get('transaction') !== NULL) {
						$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'transaction', NULL)).' class="dropdown-item">'.s("Toutes les transactions").'</a>';
					}
					$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'transaction', 'sale')).' class="dropdown-item">'.s("Ventes").'</a>';
					$h .= '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'transaction', 'purchase')).' class="dropdown-item">'.s("Achats").'</a>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	public function getExportInvoicesHeader(bool $hasVat, array $vatRates): array {

		$header = [
			'invoice_number',
			'customer_name',
			'customer_siret',
			'customer_vat',
			'date',
			'due_date',
			'payment_method',
			'payment_status'
		];

		if($hasVat) {
			$header[] = 'amount_excluding_vat';
			foreach($vatRates as $vatRate) {
				$header[] = 'vat_'.$vatRate;
			}
			$header[] = 'amount_including_vat';
		} else {
			$header[] = 'amount';
		}

		$header[] = 'url';

		return $header;

	}

	public function getExportSalesHeader(bool $hasVat): array {

		$header = [
			'sale_id',
			'invoice_id',
			'customer_name',
			'type',
			'delivery_date',
			'items',
			'shop',
			'payment_method'
		];

		if($hasVat) {
			$header[] = 'amount_excluding_vat';
			$header[] = 'vat';
			$header[] = 'amount_including_vat';
		} else {
			$header[] = 'amount';
		}

		return $header;

	}

	public function getExportItemsHeader(\structure\Structure $eStructure, bool $hasVat): array {

		$header = [
			'sale_id',
			'invoice_id',
			'item_id',
			'label',
			'product_id',
			'product_type',
		];

		if($eStructure->hasAccounting()) {
			$header[] = 'product_account';
		}

		$header = array_merge($header, [
			'customer_name',
			'type',
			'delivery_date',
			'quantity',
			'unit'
		]);

		$header[] = 'amount';
		if($hasVat) {
			$header[] = 'vat';
			$header[] = 'net_amount_excluding_vat';
			$header[] = 'net_amount_including_vat';
		} else {
			$header[] = 'net_amount';
		}

		return $header;

	}

	public function getExportCustomersHeader(\structure\Structure $eStructure): array {

		return [
			'number',
			'type',
			'private_first_name',
			'private_last_name',
			'pro_commercial_name',
			'pro_legal_name',
			'account',
			'email',
			'phone',
			'groups',
			'pro_contact_name',
			'pro_siret',
			'pro_vat',
			'invoice_street_1',
			'invoice_street_2',
			'invoice_postcode',
			'invoice_city',
			'invoice_country',
			'delivery_street_1',
			'delivery_street_2',
			'delivery_postcode',
			'delivery_city',
			'delivery_country',
			'discount',
			'opt_in',
		];

	}

}
?>
