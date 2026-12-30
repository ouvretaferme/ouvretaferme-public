<?php
namespace plant;

class AnalyzeUi {

	public function __construct() {

		\Asset::css('plant', 'analyze.css');

		\Asset::css('main', 'chart.css');
		\Asset::js('main', 'chart.js');

	}

	public function getArea(\structure\Structure $eStructure, array $seasons, int $season, ?int $seasonCompare, array $area, array $areaByGreenhouse): string {

		$getHead = fn(string $title, string $detail = '') => $this->getAreaHead($eStructure, $seasons, $season, $seasonCompare, $title, $detail);

		$h = $this->getAreaByGreenhouse($areaByGreenhouse);
		$h .= $this->getAreaSummary($seasons, $season, $seasonCompare, $area, $getHead);
		$h .= $this->getAreaContent($seasons, $season, $seasonCompare, $area, $getHead);

		return $h;

	}

	public function getAreaByGreenhouse(array $areaByGreenhouse): string {

		$record = '';
		$cards = '';

		foreach([
			'area' => s("Surface des planches"),
			'areaField' => s("En plein champ"),
			'areaGreenhouse' => s("Sous abri")
		] as $key => $label) {

			$value = s("{value} m²", \util\TextUi::number($areaByGreenhouse[$key], 0));
			$share = ($key !== 'area' and $areaByGreenhouse['area'] > 0) ? round($areaByGreenhouse[$key] / $areaByGreenhouse['area'] * 100) : NULL;

			$record .= \main\DesignUi::getRecordItem($label, $value.($share === NULL ? '' : ' <span class="color-muted util-unit">'.\util\TextUi::pc($share).'</span>'));

			$cards .= '<div class="util-card">';
				$cards .= '<div class="util-card-title">'.$label.'</div>';
				$cards .= '<div class="analyze-plant-area-value">'.$value.'</div>';

				if($share !== NULL) {
					$cards .= '<div class="util-annotation">'.s("{value} % de la surface", $share).'</div>';
				}

			$cards .= '</div>';

		}

		// Trois tuiles empilées prennent un écran entier au téléphone : les mêmes chiffres y sont une fiche. Déclaré dans DuplicateMarkupSentinel.
		$h = '<div class="hide-md-up mb-2">'.\main\DesignUi::getRecord('<ul class="util-record-list">'.$record.'</ul>', fit: 'wide').'</div>';
		$h .= '<div class="util-cards util-cards-3 mb-2 hide-sm-down">'.$cards.'</div>';

		return $h;

	}

	/**
	 * La tête d'une liste de surfaces au téléphone, qui y choisit la saison lue et celle qu'on lui compare. Les deux valent pour
	 * toutes les listes de la page, et la page reste où elle est.
	 */
	protected function getAreaHead(\structure\Structure $eStructure, array $seasons, int $season, ?int $seasonCompare, string $title, string $detail): string {

		if($seasonCompare === NULL) {
			return \main\DesignUi::getCompareHead('<h3>'.$title.'</h3>', (string)$season, $detail);
		}

		$getMenu = function(string $label, int $selected, \Closure $getSeasons) use($eStructure, $seasons): string {

			$h = '<a data-dropdown="bottom-end" class="dropdown-toggle">'.$selected.'</a>';
			$h .= '<div class="dropdown-list">';
				$h .= '<div class="dropdown-title">'.$label.'</div>';
				foreach($seasons as $choice) {
					[$read, $compare] = $getSeasons($choice);
					$url = \structure\StructureUi::urlAnalyzeCultivation($eStructure, $read, \structure\Member::AREA).'?compare='.$compare;
					$h .= '<a '.attr('href', $url).' class="dropdown-item'.($choice === $selected ? ' selected' : '').'" data-ajax-keep-scroll>'.s("Saison {value}", $choice).'</a>';
				}
			$h .= '</div>';

			return $h;

		};

		// Choisir d'un côté la saison de l'autre les échange : la même deux fois ne compare rien
		return \main\DesignUi::getCompareHead(
			'<h3>'.$title.'</h3>',
			$getMenu(s("Lire la saison"), $season, fn(int $choice) => [$choice, $choice === $seasonCompare ? $season : $seasonCompare]),
			$detail,
			$getMenu(s("Comparer avec"), $seasonCompare, fn(int $choice) => [$choice === $season ? $seasonCompare : $season, $choice])
		);

	}

	/**
	 * Une surface, une saison par colonne. Le téléphone ne garde que deux d'entre elles, l'une sous l'autre. `$getShare` rend la
	 * part d'une saison, dans la colonne que `$withShare` ajoute derrière chacune, et à la suite de la valeur au téléphone.
	 */
	protected function getAreaRow(string $label, array $seasons, int $season, ?int $seasonCompare, \Closure $getValue, ?\Closure $getShare = NULL, bool $withShare = TRUE, string $class = ''): string {

		$h = '<tr>';
			$h .= '<td class="util-list-subject'.($class === '' ? '' : ' '.$class).'">'.$label.'</td>';

			foreach($seasons as $column) {

				$share = ($getShare === NULL) ? '' : $getShare($column);

				$role = match($column) {
					$season => 'util-table-stack-action util-table-stack-action-text',
					$seasonCompare => 'util-table-compare-before',
					default => 'util-table-stack-table-only'
				};

				$h .= '<td class="text-end '.$role.(($withShare === FALSE and $column === $season) ? ' selected' : '').'">';
					$h .= $getValue($column);
					if($share !== '') {
						$h .= ' <span class="util-annotation util-table-stack-card-only">'.$share.'</span>';
					}
				$h .= '</td>';

				if($withShare) {
					$h .= '<td class="util-table-stack-table-only">'.($share === '' ? '' : '<div class="util-annotation">'.$share.'</div>').'</td>';
				}

			}

		$h .= '</tr>';

		return $h;

	}

	protected function getAreaTable(array $seasons, string $head, string $rows): string {

		$h = '<table class="util-table-stack util-list-cards util-list-cards-plain util-table-compare util-table-stack-bands">';
			$h .= '<thead>';
				$h .= $head;
				$h .= '<tr>';
					$h .= '<th></th>';
					foreach($seasons as $season) {
						$h .= '<th class="analyze-plant-area-season">'.$season.'</th>';
						$h .= '<th></th>';
					}
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>'.$rows.'</tbody>';
		$h .= '</table>';

		return $h;

	}

	public function getAreaSummary(array $seasons, int $season, ?int $seasonCompare, array $area, \Closure $getHead): string {

		$title = s("Surfaces développées");
		$detail = s("Surface réellement couverte par des séries au cours de la saison");

		$h = '<br class="hide-sm-down"/>';

		$h .= '<div class="hide-sm-down">';
			$h .= '<h3 class="mb-0">'.$title.'</h3>';
			$h .= '<div class="util-annotation mb-1">'.$detail.'</div>';
		$h .= '</div>';

		$h .= '<div class="mb-2">';

			$h .= '<table class="util-table-stack util-list-cards util-list-cards-plain util-table-compare util-table-stack-bands">';

				$h .= '<thead>';
					$h .= $getHead($title, $detail);
					$h .= '<tr>';
						$h .= '<th></th>';
						foreach($seasons as $column) {
							$h .= '<th class="text-end">'.s("Saison {value}", $column).'</th>';
						}
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					foreach([
						'Annual' => s("Espèces annuelles"),
						'Perennial' => s("Espèces pérennes"),
					] as $type => $label) {
						$h .= $this->getAreaRow($label, $seasons, $season, $seasonCompare, fn(int $column) => s("{value} m²", \util\TextUi::number($area[$column]['bedsAreaDeveloped'.$type] + $area[$column]['blockAreaDeveloped'.$type], precision: 0)), withShare: FALSE);
					}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}


	public function getAreaContent(array $seasons, int $season, ?int $seasonCompare, array $area, \Closure $getHead): string {

		$getRow = fn(string $label, \Closure $getValue) => $this->getAreaRow($label, $seasons, $season, $seasonCompare, $getValue);
		$getAreaRow = fn(string $label, string $property) => $getRow($label, fn(int $column) => s("{value} m²", \util\TextUi::number($area[$column][$property], 0)));
		$getBedsRow = fn(string $label, string $property) => $this->getAreaRow(
			\Asset::icon('arrow-return-right').' '.$label,
			$seasons,
			$season,
			$seasonCompare,
			fn(int $column) => s("{value} m²", \util\TextUi::number($area[$column][$property], 0)),
			fn(int $column) => $area[$column]['bedsArea'] > 0 ? \util\TextUi::pc($area[$column][$property] / $area[$column]['bedsArea'] * 100) : '',
			class: 'text-sm'
		);

		$title = s("Cultures sur planches permanentes");

		$h = '<h3 class="hide-sm-down">'.$title.'</h3>';

		$h .= '<div class="mb-2">';

			$rows = $getRow(s("Nombre de planches déclarées"), fn(int $column) => $area[$column]['beds']);
			$rows .= $getAreaRow(s("Surface des planches déclarées"), 'bedsArea');

			if($area[last($seasons)]['beds'] > 0) {
				$rows .= $getBedsRow(s("Surface cultivée avec des espèces annuelles"), 'bedsAreaAnnual');
				$rows .= $getBedsRow(s("Surface cultivée avec des espèces pérennes"), 'bedsAreaPerennial');
				$rows .= $getRow(s("Nombre d'espèces cultivées"), fn(int $column) => $area[$column]['bedsPlants']);
			}

			$h .= $this->getAreaTable($seasons, $getHead($title), $rows);

			$title = s("Pour les espèces annuelles");

			$h .= '<br/>';
			$h .= '<h4 class="hide-sm-down">'.$title.'</h4>';

			$rows = $getAreaRow(s("Surface développée"), 'bedsAreaDevelopedAnnual');
			$rows .= $getRow(s("Taux d'utilisation annuel des planches cultivées"), fn(int $column) => $area[$column]['bedsAreaRateAnnual'] ? \util\TextUi::number($area[$column]['bedsAreaRateAnnual'], 1) : \util\TextUi::none());

			$h .= $this->getAreaTable($seasons, $getHead($title), $rows);

		$h .= '</div>';

		$title = s("Cultures sur surfaces libres et planches temporaires");

		$h .= '<br class="hide-sm-down"/>';
		$h .= '<h3 class="hide-sm-down">'.$title.'</h3>';

		$h .= '<div>';

			$rows = $getAreaRow(s("Surface développée avec des espèces annuelles"), 'blockAreaDevelopedAnnual');
			$rows .= $getAreaRow(s("Surface développée avec des espèces pérennes"), 'blockAreaDevelopedPerennial');
			$rows .= $getRow(s("Nombre d'espèces cultivées"), fn(int $column) => $area[$column]['blockPlants']);

			$h .= $this->getAreaTable($seasons, $getHead($title), $rows);

		$h .= '</div>';

		return $h;

	}

	public function getPlant(int $season, \Collection $ccCultivationPlant, \Search $search): string {

		$h = '';

		if($ccCultivationPlant->offsetExists($season) === FALSE) {
			$h = \main\DesignUi::getEmpty(s("Aucune espèce n'a été cultivée dans une série cette année."));
		} else {
			$h .= '<div>';
				$h .= $this->getSearch($search, 'analyze-plant-search');
			$h .= '</div>';
			$h .= '<div class="analyze-chart-table">';
				$h .= $this->getBestPlantsPie($ccCultivationPlant, $season);
				$h .= $this->getBestPlantsTable($ccCultivationPlant, $season, clone $search);
			$h .= '</div>';
		}


		return $h;

	}

	public function getFamily(int $season, array $area, \Collection $ccCultivationFamily, \Search $search): string {

		$h = '';

		if($ccCultivationFamily->offsetExists($season) === FALSE) {
			$h = \main\DesignUi::getEmpty(s("Aucune famille botanique n'a été cultivée dans une série cette année."));
		} else {
			$h .= '<div>';
				$h .= $this->getSearch($search, 'analyze-family-search');
			$h .= '</div>';
			$h .= '<div class="analyze-chart-table">';
				$h .= $this->getBestFamiliesPie($ccCultivationFamily, $season);
				$h .= $this->getBestFamiliesTable($ccCultivationFamily, $area, $season, clone $search);
			$h .= '</div>';
		}


		return $h;

	}

	public function getRotation(\structure\Structure $eStructure, array $seasons, array $area, \Collection $cPlantFamily, \Collection $cBed, array $rotations): string {

		$h = '';

		if($cPlantFamily->empty()) {
			$h .= \main\DesignUi::getEmpty(s("Aucune famille botanique n'a été cultivée sur planche permanente cette année."));
		} else {

			$h .= \main\DesignUi::getCallout('info', s("Les rotations ne peuvent être affichées que pour les planches permanentes."));

			$h .= '<div class="tabs tabs-v" id="plant-rotation" onrender="'.encode('Lime.Tab.restore(this, "family-'.$cPlantFamily->first()['id'].'")').'">';

				$h .= '<div class="tabs-item">';
					foreach($cPlantFamily as $ePlantFamily) {
						$h .= \main\DesignUi::getTabItem('family-'.$ePlantFamily['id'], encode($ePlantFamily['name']));
					}
				$h .= '</div>';
				$h .= '<div class="tabs-panel">';

				foreach($cPlantFamily as $ePlantFamily) {

					$h .= '<div class="tab-panel" data-tab="family-'.$ePlantFamily['id'].'">';
						$h .= $this->getRotationByFamily($eStructure, $seasons, $area, $ePlantFamily, $cBed, $rotations);
					$h .= '</div>';

				}

				$h .= '</div>';
			$h .= '</div>';

		}


		return $h;

	}

	protected function getRotationByFamily(\structure\Structure $eStructure, array $seasons, array $area, \reference\PlantFamily $ePlantFamily, \Collection $cBed, array $rotations): string {

		$seasonsDisplayed = count($seasons);
		$currentSeason = last($seasons);

		$beds = $this->getRotationByBed($ePlantFamily, $cBed, $rotations);

		$h = '<h2>'.encode($ePlantFamily['name']).'</h2>';
		$h .= '<div class="util-overflow-sm">';
			$h .= '<table class="analyze-rotation">';
				$h .= '<thead>';
					$h .= '<tr>';
						foreach($seasons as $season) {
							$h .= '<th class="text-center">'.$season.'</th>';
						}
						$h .= '<th class="text-end">'.s("Surface").'</th>';
						$h .= '<th></th>';
						$h .= '<th class="text-center">'.s("Planches").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					$h .= '<tr>';
						$h .= '<td class="analyze-rotation-seen" colspan="'.$seasonsDisplayed.'">';
							if(count($seasons) > 1) {
								$h .= '<span class="analyze-rotation-label">'.s("Pas vu sur la période").'</span>';
							}
							$h .= '<span class="color-muted">'.str_repeat(' '.\Asset::icon('x-circle'), count($seasons)).'</span>';
						$h .= '</td>';

						$h .= $this->getRotationDisplay(
							$eStructure, $currentSeason,
							$ePlantFamily,
							$this->getRotationByNumber($cBed, $beds, 0),
							$area,
							['seen' => 0]
						);

					$h .= '</tr>';

					foreach(array_reverse($seasons) as $seasonLine) {

						$h .= '<tr>';

							foreach($seasons as $seasonColumn) {

								if($seasonColumn === $seasonLine) {
									$h .= '<td class="analyze-rotation-yes">'.\Asset::icon('check-circle').'</td>';
								} else if($seasonColumn > $seasonLine) {
									$h .= '<td class="analyze-rotation-no">'.\Asset::icon('x-circle').'</td>';
								} else {
									$h .= '<td class="analyze-rotation-unknown">?</td>';
								}

							}

							$h .= $this->getRotationDisplay(
								$eStructure, $currentSeason,
								$ePlantFamily,
								$this->getRotationBySeason($ePlantFamily, $seasonLine, $rotations),
								$area,
								['last' => $seasonLine]
							);

						$h .= '</tr>';

					}


					if(count($seasons) > 1) {

						for($i = 1; $i <= $seasonsDisplayed; $i++) {

							$h .= '<tr>';

								$h .= '<td class="analyze-rotation-seen" colspan="'.$seasonsDisplayed.'">';
									$h .= '<span class="analyze-rotation-label">'.p("Vu {value} fois sur la période", "Vu {value} fois sur la période", $i).'</span>';
									$h .= '<span class="color-success">'.str_repeat(' '.\Asset::icon('check-circle'), $i).'</span>';
								$h .= '</td>';

								$h .= $this->getRotationDisplay(
									$eStructure, $currentSeason,
									$ePlantFamily,
									$this->getRotationByNumber($cBed, $beds, $i),
									$area,
									['seen' => $i]
								);

							$h .= '</tr>';

						}

					}

				$h .= '</tbody>';
			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	protected function getRotationDisplay(\structure\Structure $eStructure, int $currentSeason, \reference\PlantFamily $ePlantFamily, array $stats, array $area, array $search) {

		[
			'area' => $areaBeds,
			'cBed' => $cBed
		] = $stats;

		$h = '<td class="text-end">';
			$h .= s("{value} m²", \util\TextUi::number($areaBeds, 0));
		$h .= '</td>';
		$h .= '<td class="util-annotation td-min-content">';
			if($area['bedsArea'] > 0) {
				$h .= \util\TextUi::pc($areaBeds / $area['bedsArea'] * 100);
			}
		$h .= '</td>';

		$h .= '<td class="text-center">';
			if($cBed->count() > 0) {
				$h .= '<a href="'.\structure\StructureUi::urlHistory($eStructure, $currentSeason).'?'.http_build_query(['family' => $ePlantFamily['id']] + $search + ['bed' => 1]).'" class="btn btn-outline-primary">'.$cBed->count().'</a>';
			}
		$h .= '</td>';

		return $h;

	}

	public function getRotationByBed(\reference\PlantFamily $ePlantFamily, \Collection $cBed, array $rotations) {

		$beds = [];
		foreach($cBed as $eBed) {
			$beds[$eBed['id']] = 0;
		}

		return array_replace($beds, $rotations[$ePlantFamily['id']]['bed'] ?? []);

	}

	public function getRotationByNumber(\Collection $cBed, array $beds, int $seen) {

		$area = 0;
		$cBedSelected = new \Collection();

		foreach($beds as $bed => $bedSeen) {

			if($seen === $bedSeen) {

				$eBed = $cBed[$bed];

				$area += $eBed['area'];
				$cBedSelected[] = $eBed;

			}

		}

		return [
			'area' => $area,
			'cBed' => $cBedSelected
		];

	}

	public function getRotationBySeason(\reference\PlantFamily $ePlantFamily, int $season, array $rotations) {

		$list = $rotations[$ePlantFamily['id']]['last'][$season] ?? [];

		$area = 0;
		$cBedSelected = new \Collection();

		foreach($list as $bed => ['bed' => $eBed, 'plants' => $cPlant]) {
			$area += $eBed['area'];
			$cBedSelected[] = $eBed;
		}

		return [
			'area' => $area,
			'cBed' => $cBedSelected
		];

	}

	public function getSearch(\Search $search, string $id): string {

		$h = '<div id="'.$id.'" class="util-block-search '.($search->empty() ? 'hide' : '').' mt-1">';

			$form = new \util\FormUi();
			$url = LIME_REQUEST_PATH;

			$h .= $form->openAjax($url, ['method' => 'get', 'class' => 'util-search']);
				$h .= $form->searchField($form->select('cycle', [
					Plant::ANNUAL => s("Annuelles"),
					Plant::PERENNIAL => s("Pérennes"),
				], $search->get('cycle')), s("Cycle"));
				$h .= $form->searchField($form->select('use', [
					\series\Series::BED => s("Cultures sur planches"),
					\series\Series::BLOCK => s("Cultures sur surfaces libres"),
				], $search->get('use')), s("Utilisation du sol"));
				$h .= $form->searchSubmit($url, TRUE);
			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	protected function getBestPlantsTable(\Collection $ccCultivationPlant, int $season, \Search $search): string {

		$search->validateSort(['plant', 'area'], 'area-');

		$ccCultivationPlant[$season]->sort($search->buildSort([
			'plant' => fn($direction) => [
				'plant' => ['name' => $direction]
			]
		]));

		$hasBefore = $ccCultivationPlant->offsetExists($season - 1);

		$area = $ccCultivationPlant[$season]->sum('area');
		$areaBefore = $hasBefore ? $ccCultivationPlant[$season - 1]->sum('area') : 0;

		$h = '<div>';

			$h .= '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasBefore ? ' util-table-compare-years' : '').' util-table-compare-open util-table-stack-bands">';

				$h .= '<thead>';

					$h .= \main\DesignUi::getCompareHead(
						s("Espèce"),
						s("Surface {value}", $season),
						$hasBefore ? s("Récolté {value}", $season) : s("Récolté"),
						$hasBefore ? (string)($season - 1) : ''
					);

					$h .= '<tr>';
						$h .= '<th></th>';
						$h .= '<th colspan="4" class="text-center">'.$season.'</th>';
						$h .= '<th colspan="4" class="text-center color-muted">'.($season - 1).'</th>';
					$h .= '</tr>';

					$h .= '<tr>';
						$h .= '<th>'.$search->linkSort('plant', s("Espèce")).'</th>';
						$h .= '<th colspan="2" class="text-center">'.$search->linkSort('area', s("Surface"), SORT_DESC).'</th>';
						$h .= '<th colspan="2" class="text-center">'.s("Récolté").'</th>';
						$h .= '<th colspan="2" class="text-center color-muted">'.s("Surface").'</th>';
						$h .= '<th colspan="2" class="text-center color-muted">'.s("Récolté").'</th>';
					$h .= '</tr>';

				$h .= '</thead>';
				$h .= '<tbody>';

					foreach($ccCultivationPlant[$season] as $eCultivationPlant) {

						$ePlant = $eCultivationPlant['plant'];
						$eCultivationPlantBefore = $ccCultivationPlant[$season - 1][$ePlant['id']] ?? new \series\Cultivation();

						$url = PlantUi::url($ePlant);

						$harvested = [];

						foreach($eCultivationPlant['harvested'] ?? [] as $unit => $value) {
							$harvested[] = \product\UnitUi::getValue(round($value), $unit, short: TRUE);
						}

						$name = '<a href="'.$url.'" class="util-table-row-name">'.encode($ePlant['name']).'</a>';

						$h .= '<tr>';
							$h .= '<td>';
								$h .= \main\DesignUi::getVignette('span', PlantUi::getVignette($ePlant, '2rem'), '<span>'.\main\DesignUi::getCompareSubject($name, implode(' · ', $harvested)).'</span>');
							$h .= '</td>';
							$h .= $this->getBestPlantsYear($eCultivationPlant, $area);
							$h .= $this->getBestPlantsYear($eCultivationPlantBefore, $areaBefore, TRUE);
							if($hasBefore) {
								$h .= $this->getCardBefore($eCultivationPlantBefore);
							}
							$h .= \main\DesignUi::getCompareOpen($url);
						$h .= '</tr>';

					}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * La surface de la saison d'avant dans la carte, sous celle de la saison lue.
	 */
	private function getCardBefore(\series\Cultivation $eCultivationBefore): string {
		return '<td class="util-table-compare-before util-table-stack-card-only">'.($eCultivationBefore->empty() ? \util\TextUi::none() : $this->getCultivationArea($eCultivationBefore)).'</td>';
	}

	private function getCultivationArea(\series\Cultivation $eCultivation): string {
		return s("{value} m²", \util\TextUi::number($eCultivation['area']));
	}

	protected function getBestPlantsYear(\series\Cultivation $eCultivation, int $area, bool $before = FALSE): string {

		// La carte du téléphone ne garde de ces colonnes que la surface de la saison lue
		$class = 'util-table-stack-table-only'.($before ? ' color-muted' : '');

		if($eCultivation->empty()) {

			$h = '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
			$h .= '<td class="'.$class.'"></td>';
			$h .= '<td class="text-end '.$class.'">'.\util\TextUi::none().'</td>';
			$h .= '<td class="'.$class.'"></td>';

			return $h;

		}

		$h = '<td class="text-end '.($before ? $class : 'util-table-stack-action util-table-stack-action-text').'">';
			$h .= $this->getCultivationArea($eCultivation);
		$h .= '</td>';
		$h .= '<td class="util-annotation util-table-stack-table-only">';
			if($area > 0) {
				$h .= \util\TextUi::pc($eCultivation['area'] / $area * 100);
			}
		$h .= '</td>';
		$h .= '<td class="text-end '.$class.'">';

			// Sans récolte pesée, le tiret ; l'unité reste vide, elle appartient à sa valeur
			if(($eCultivation['harvested'] ?? []) === []) {
				$h .= \util\TextUi::none();
			} else {

				$position = 0;

				foreach($eCultivation['harvested'] as $unit => $value) {

						$h .= '<div style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
							$h .= \util\TextUi::number(round($value), 0);
						$h .= '</div>';

				}

			}

		$h .= '</td>';
		$h .= '<td class="'.$class.' pl-0">';

			if($eCultivation['harvested'] !== NULL) {

				$position = 0;

				foreach($eCultivation['harvested'] as $unit => $value) {

						$h .= '<div style="'.(($position++ % 2) ? 'opacity: 0.66' : '').'">';
							$h .= \product\UnitUi::getSingular($unit, short: TRUE);
						$h .= '</div>';

				}

			}

		$h .= '</td>';

		return $h;

	}

	public function getBestPlantsPie(\Collection $ccCultivationPlant, int $season): string {

		$cCultivationPlant = $ccCultivationPlant[$season];

		return new \main\ChartUi()->buildPie(
			s("Répartition des espèces pour la saison {value}", $season),
			$cCultivationPlant,
			'area',
			fn($eCultivationPlant) => $eCultivationPlant['plant']['name']
		);

	}

	protected function getBestFamiliesTable(\Collection $ccCultivationFamily, array $area, int $season, \Search $search): string {

		$search->validateSort(['family', 'area'], 'area-');

		$ccCultivationFamily[$season]->sort($search->buildSort([
			'family' => fn($direction) => [
				'family' => ['name' => $direction]
			]
		]));

		$hasBefore = $ccCultivationFamily->offsetExists($season - 1);
		$hasReturn = ($search->get('use') === \series\Series::BED and $search->get('cycle') !== \series\Series::PERENNIAL);

		$areaCurrent = $ccCultivationFamily[$season]->sum('area');
		$areaBefore = $hasBefore ? $ccCultivationFamily[$season - 1]->sum('area') : 0;

		$bedsArea = ($search->get('cycle') === \series\Series::ANNUAL) ? 'bedsAreaAnnual' : 'bedsArea';

		// Sans surface permanente, il n'y a pas de taux d'utilisation : la cellule reste vide
		$getReturn = fn(\series\Cultivation $eCultivation, int $season) => ($eCultivation['areaPermanent'] > 0) ? round($area[$season][$bedsArea] / $eCultivation['areaPermanent'], 1) : NULL;
		$getReturnValue = fn(?float $return) => ($return === NULL) ? '' : \util\TextUi::number($return, 1);

		$h = '<div>';

			$h .= '<table class="analyze-values util-table-stack util-list-cards util-table-compare'.($hasBefore ? ' util-table-compare-years' : '').' util-table-stack-bands">';

				$h .= '<thead>';

					$h .= \main\DesignUi::getCompareHead(s("Famille"), s("Surface {value}", $season), $hasReturn ? s("Années de retour") : '', $hasBefore ? (string)($season - 1) : '');

					$h .= '<tr>';
						$h .= '<th rowspan="2">'.$search->linkSort('family', s("Espèce")).'</th>';
						$h .= '<th colspan="4" class="text-center">'.s("Surface").'</th>';
						if($search->get('use') === \series\Series::BED) {
							$h .= '<th colspan="4" class="text-center">'.s("Années de retour<br/><small>(sur planches permanentes)</small>").'</th>';
						}
					$h .= '</tr>';

					$h .= '<tr>';
						$h .= '<th class="text-end">'.$search->linkSort('area', $season, SORT_DESC).'</th>';
						$h .= '<th></th>';
						$h .= '<th class="text-end">'.($season - 1).'</th>';
						$h .= '<th></th>';
						if($search->get('use') === \series\Series::BED) {
							$h .= '<th class="text-end">'.$season.'</th>';
							$h .= '<th class="text-end">'.($season - 1).'</th>';
						}
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';

					foreach($ccCultivationFamily[$season] as $familyKey => $eCultivationFamily) {

						$eCultivationFamilyBefore = $ccCultivationFamily[$season - 1][$familyKey] ?? new \series\Cultivation();

						$name = $eCultivationFamily['family']->empty() ? '<i>'.s("Non renseignée").'</i>' : encode($eCultivationFamily['family']['name']);
						$return = $hasReturn ? $getReturn($eCultivationFamily, $season) : NULL;

						$h .= '<tr>';
							$h .= '<td>'.\main\DesignUi::getCompareSubject($name, ($return === NULL) ? '' : p("{value} an", "{value} ans", $return, ['value' => $getReturnValue($return)])).'</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">';
								$h .= $this->getCultivationArea($eCultivationFamily);
							$h .= '</td>';
							$h .= '<td class="util-annotation util-table-stack-table-only">';
								if($areaCurrent > 0) {
									$h .= \util\TextUi::pc($eCultivationFamily['area'] / $areaCurrent * 100);
								}
							$h .= '</td>';

							if($eCultivationFamilyBefore->notEmpty()) {
								$h .= '<td class="text-end util-table-stack-table-only">';
									$h .= $this->getCultivationArea($eCultivationFamilyBefore);
								$h .= '</td>';
								$h .= '<td class="util-annotation util-table-stack-table-only">';
									if($areaBefore > 0) {
										$h .= \util\TextUi::pc($eCultivationFamilyBefore['area'] / $areaBefore * 100);
									}
								$h .= '</td>';
							} else {
								$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::none().'</td>';
								$h .= '<td class="util-table-stack-table-only"></td>';
							}

							if($hasReturn) {
								$h .= '<td class="text-end util-table-stack-table-only">'.$getReturnValue($return).'</td>';
								// Une famille absente l'an d'avant n'a pas de comparaison : le tiret
								$h .= '<td class="text-end util-table-stack-table-only">'.($eCultivationFamilyBefore->empty() ? \util\TextUi::none() : $getReturnValue($getReturn($eCultivationFamilyBefore, $season - 1))).'</td>';
							}

							if($hasBefore) {
								$h .= $this->getCardBefore($eCultivationFamilyBefore);
							}

						$h .= '</tr>';

					}

				$h .= '</tbody>';
			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	public function getBestFamiliesPie(\Collection $ccCultivationFamily, int $season): string {

		$cCultivationFamily = $ccCultivationFamily[$season];

		return new \main\ChartUi()->buildPie(
			s("Répartition des familles pour la saison {value}", $season),
			$cCultivationFamily,
			'area',
			fn($eCultivationFamily) => $eCultivationFamily['family']->empty() ? s("Non renseignée") : $eCultivationFamily['family']['name']
		);

	}

	public function getSeason(array $seasons, int $selectedSeason, \Closure $url): string {

		if(count($seasons) === 1) {
			return s("Saison {value}", $selectedSeason);
		}

		$items = [];

		foreach($seasons as $season) {
			$items[] = [
				'url' => $url($season),
				'label' => s("Saison {value}", $season),
				'selected' => ($season === $selectedSeason)
			];
		}

		return new \main\DesignUi()->getSeason(s("Saison {value}", $selectedSeason), $items);

	}

}
?>
