<?php
namespace series;

class CsvUi {

	public function __construct() {

		\Asset::css('main', 'csv.css');

	}

	public static function convertUnit(string $unit): string {

		return match($unit) {
			'kg' => 'kg',
			'bunch' => 'bunch',
			'bte' => 'bunch',
			'botte' => 'bunch',
			'b' => 'bunch',
			'bqt' => 'bunch',
			'unit' => 'unit',
			'pc' => 'unit',
			'pièce' => 'unit',
			'u' => 'unit',
			'p' => 'unit',
			'bqte' => 'kg',
			'' => 'kg',
			default => $unit
		};

	}

	public function getExportTimesheetHeader(): array {

		return [
			'date',
			'user',
			'category',
			'action',
			'time',
			'series_id',
			'series_name',
			'species',
			'variety',
			'harvest_quantity',
			'harvest_unit',
			'harvest_size',
		];

	}

	public function getExportTasksHeader(): array {

		return [
			'week_planned',
			'week_done',
			'category',
			'action',
			'time',
			'time_expected',
			'series_id',
			'series_name',
			'species',
			'variety',
			'tools',
			'methods',
			'description',
			'harvest_quantity',
			'harvest_unit',
			'harvest_size',
		];

	}

	public function getExportHarvestsHeader(): array {

		return [
			'date',
			'series_id',
			'series_name',
			'species',
			'variety',
			'harvest_quantity',
			'harvest_unit',
			'harvest_size',
		];

	}

	public function getExportSeedlingHeader(): array {

		return [
			'species',
			'variety',
			'planting_type',
			'seed_supplier',
			'weight_seed_1000',
			'seeds_needed',
			'seeds_stock',
			'seeds_stock_grams',
			'seeds_to_buy',
			'seeds_to_buy_grams',
			'young_plants_to_produce',
			'plant_supplier',
			'young_plants_to_buy',
			'series_count',
			'series_names',
		];

	}

	public function getExportCultivationsHeader(?int $maxVarieties): array {

		$columns = [
			'season',
			'series_id',
			'series_name',
			'mode',
			'use',
			'species',
			'planting_type',
			'seeds_per_hole',
			'young_plants_tray',
			'sowing_date',
			'planting_date',
			'first_harvest_date',
			'last_harvest_date',
			'block_area',
			'block_density',
			'block_spacing_rows',
			'block_spacing_plants',
			'bed_length',
			'bed_density',
			'bed_rows',
			'bed_spacing_plants',
			'finished',
			'harvest_unit',
			'yield_expected_area',
			'yield_got_area'
		];

		for($i = 0; $i < $maxVarieties; $i++) {
			$columns[] = 'variety_name';
			$columns[] = 'variety_part';
		}

		return $columns;

	}

	public function getExportSoilHeader(?int $maxSpecies): array {

		$columns = [
			'parcel',
			'block',
			'bed',
			'series_id',
			'series_name',
			'length',
			'area',
			'date_begin',
			'date_end'
		];

		for($i = 0; $i < $maxSpecies; $i++) {
			$columns[] = 'species';
		}

		return $columns;

	}

	/**
	 * L'écran de conflits, commun au téléversement d'un fichier et à la copie du plan d'une ferme.
	 *
	 * `$action` est ce que le bouton déclenche, et `$extra` ce qui s'ajoute sous lui : la copie y
	 * met sa troisième issue, le téléversement n'en a pas. Deux écrans qui montrent les mêmes
	 * conflits ne se ressemblent pas par accident, ils sont le même écran.
	 */
	public function getImportFile(\structure\Structure $eStructure, array $data, \Collection $cAction, string $action = '', string $extra = '', ?string $documentation = NULL): string {

		$documentation ??= \learning\HelpUi::url('ie-series');

		// ⚠️ D'où viennent les données, pour les quatre familles de conflits qui le nomment. Un
		// écran de copie qui parle d'un fichier CSV envoie corriger quelque chose qui n'existe pas :
		// la source est le plan d'une autre ferme, et ce qui manque se règle chez celle d'arrivée.
		// Les messages ligne à ligne, eux, ne le nomment pas — un plan exporté par le produit ne
		// porte jamais une date mal formée ni un mode inconnu.
		$source = ($documentation !== '') ? s("le fichier CSV") : s("le plan copié");


		$action = ($action !== '') ? $action : '<a data-ajax="/series/csv:doCreateCultivations" post-id="'.$eStructure['id'].'" class="btn btn-secondary" data-waiter="'.s("Importation en cours…").'">'.p("Importer la série", "Importer les {value} séries", $data['seriesCount']).'</a>';


		['import' => $import, 'seriesCount' => $seriesCount, 'errorsCount' => $errorsCount, 'errorsGlobal' => $errorsGlobal, 'infoGlobal' => $infoGlobal] = $data;

		$h = '';

		if($errorsCount > 0) {

			$h .= \main\CsvUi::getGlobalErrors($errorsCount, $documentation);

			// La troisième issue, quand l'appelant en propose une : écarter ce qui bloque et
			// copier le reste. Le téléversement n'en a pas — on y corrige le fichier et on
			// recommence, ce que la copie ne permet pas puisqu'il n'y a pas de fichier.
			$h .= $extra;

		} else if($seriesCount > 0) {
			$consequences = [
				['icon' => 'flower1', 'text' => p("<b>La série</b> sera créée dans votre ferme.", "<b>Les {value} séries</b> seront créées dans votre ferme.", $seriesCount)]
			];

			if($infoGlobal['varieties']) {
				$consequences[] = ['icon' => 'flower2', 'text' => s("<b>Les variétés manquantes</b> seront créées dans votre ferme.")];
			}

			if(
				$infoGlobal['beds'] and
				$eStructure->conf(\map\Configuration::class)['defaultBedWidth']
			) {

				$params = [
					'defaultAlleyWidth' => $eStructure->conf(\map\Configuration::class)['defaultAlleyWidth'],
					'defaultBedWidth' => $eStructure->conf(\map\Configuration::class)['defaultBedWidth'],
					'link' => '<a href="/map/configuration:updateCrop?structure='.$eStructure['id'].'&id='.$eStructure->conf(\map\Configuration::class)['id'].'">'
				];

				if($eStructure->conf(\map\Configuration::class)['defaultAlleyWidth']) {
					$bed = s("<b>Les séries sur planches</b> prendront une largeur de planche de {defaultBedWidth} cm et des allées de {defaultAlleyWidth} cm, les valeurs par défaut de votre ferme (<link>modifier</link>).", $params);
				} else {
					$bed = s("<b>Les séries sur planches</b> prendront une largeur de planche de {defaultBedWidth} cm, la valeur par défaut de votre ferme (<link>modifier</link>).", $params);
				}

				$consequences[] = ['icon' => 'rulers', 'text' => $bed];

			}

			$h .= \main\DesignUi::getWeigh(
				'info',
				($documentation !== '') ? 'upload' : 'copy',
				($documentation !== '') ?
					p("Importer la série", "Importer les {value} séries", $seriesCount) :
					p("Copier la série", "Copier les {value} séries", $seriesCount),
				NULL,
				$consequences,
				[],
				TRUE
			);

			$h .= '<div class="mb-2">'.$action.'</div>';
		}

		foreach($errorsGlobal as $type => $values) {

			if(empty($values)) {
				continue;
			}

			switch($type) {

				case 'beds' :
					$h .= '<div class="util-block">';
						$h .= '<h4 class="color-danger">'.s("Largeur des planches").'</h4>';
						$h .= '<p>'.s("Indiquez la largeur par défaut des planches de votre ferme.").'</p>';
						$h .= '<a href="/map/configuration:updateCrop?structure='.$eStructure['id'].'&id='.$eStructure->conf(\map\Configuration::class)['id'].'" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Configurer les planches").'</a>';
					$h .= '</div>';
					break;

				case 'harvestUnit' :
					$h .= '<div class="util-block">';
						$h .= '<h4 class="color-danger">'.s("Unités de récolte").'</h4>';
						$h .= '<p>'.s("Les unités de récolte peuvent être <i>kg</i>, <i>bunch</i> (pour botte) ou <i>unit</i> (pour unité ou pièce). <br/>Certaines unités de récolte ne correspondent pas :").'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

				case 'species' :
					$h .= '<div class="util-block">';
						$h .= '<h4 class="color-danger">'.s("Espèces manquantes").'</h4>';
						$h .= '<p>'.s("Les espèces suivantes, utilisées dans {source}, n'existent pas ou sont désactivées sur votre ferme. Ajoutez-les à votre ferme, ou faites-les correspondre à une espèce existante :", ['source' => $source, 'link' => '<a href="'.\plant\PlantUi::urlManage($eStructure).'" target="_blank">']).'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
						$h .= '<a href="'.\plant\PlantUi::urlManage($eStructure).'" target="_blank" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter des espèces").'</a>';
					$h .= '</div>';
					break;

				case 'tools' :
					$h .= '<div class="util-block">';
						$h .= '<h4 class="color-danger">'.s("Plateaux de semis manquants").'</h4>';
						$h .= '<p>'.s("Les plateaux de semis suivants sont utilisés dans {source} et n'existent pas sur votre ferme :", ['source' => $source]).'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
						$h .= '<a href="'.\work\ToolUi::urlManage($eStructure).'" target="_blank" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter des plateaux de semis").'</a>';
					$h .= '</div>';
					break;

				case 'seasons' :
					$h .= '<div class="util-block">';
						$h .= '<h4 class="color-danger">'.s("Saisons inconnues").'</h4>';
						$h .= '<p>'.s("Les saisons suivantes, utilisées dans {source}, ne sont pas ouvertes sur votre ferme :", ['source' => $source]).'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
						$h .= '<a href="'.\structure\StructureUi::urlCultivationSeries($eStructure).'" target="_blank" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter des saisons").'</a>';
					$h .= '</div>';
					break;

			}

		}

		foreach($infoGlobal as $type => $values) {

			if(empty($values)) {
				continue;
			}

			switch($type) {

				case 'speciesPerennial' :
					$h .= '<div class="util-block">';
						$h .= '<h4>'.s("Espèces pérennes").'</h4>';
						$h .= '<p>'.s("Les cultures des espèces pérennes suivantes ne seront pas importées :").'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

				case 'varieties' :
					$h .= '<div class="util-block">';
						$h .= '<h4>'.s("Nouvelles variétés").'</h4>';
						$h .= '<p>'.s("Les variétés suivantes sont utilisées dans {source} et seront ajoutées à votre ferme :", ['source' => $source]).'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

				// ⚠️ Réactivées et non ajoutées : elles sont déjà sur la ferme, le référentiel y
				// est copié en entier à sa création. Le mot compte — proposer d'« ajouter » une
				// espèce qu'on possède déjà envoie chercher ce qui est là.
				case 'speciesActivate' :
					$h .= '<div class="util-block">';
						$h .= '<h4>'.s("Espèces désactivées").'</h4>';
						$h .= '<p>'.s("Les espèces suivantes ne sont pas activées sur votre ferme et le seront par cette copie :").'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

				// ⚠️ Une information et non une erreur : la culture passe, seul son plateau reste
				// vide. Le nombre de cultures n'est pas dit ici — la liste des plateaux suffit à
				// savoir ce qui manque, et c'est chez soi qu'on les recrée si on y tient.
				case 'toolsMissing' :
					$h .= '<div class="util-block">';
						$h .= '<h4>'.s("Plateaux de semis absents").'</h4>';
						$h .= '<p>'.s("Les plateaux de semis suivants n'existent pas sur votre ferme. Les cultures seront copiées sans leur plateau :").'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

				case 'speciesCreate' :
					$h .= '<div class="util-block">';
						$h .= '<h4>'.s("Nouvelles espèces").'</h4>';
						$h .= '<p>'.s("Les espèces suivantes n'existent pas sur votre ferme et y seront ajoutées :").'</p>';
						$h .= '<p style="font-style: italic">'.encode(implode(', ', $values)).'</p>';
					$h .= '</div>';
					break;

			}

		}

		$h .= '<div class="util-overflow-lg util-overflow-lg-auto">';

			$h .= '<table class="tbody-even">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th colspan="2">'.s("Espèce").'</th>';
						$h .= '<th></th>';
						$h .= '<th>'.s("Saison").'</th>';
						$h .= '<th>'.s("Implantation").'</th>';
						$h .= '<th>'.s("Semis").'</th>';
						$h .= '<th>'.s("Plantation").'</th>';
						$h .= '<th>'.s("Récolte").'</th>';
						$h .= '<th>'.s("Espacement").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				foreach($import as ['series' => $series, 'cultivations' => $cultivations]) {

					$h .= '<tbody>';

						$h .= '<tr>';
							$h .= '<th colspan="9">';
								$h .= '<b>'.s("Série {value}", in_array($series['name'], [NULL, ''], TRUE) ? \util\TextUi::none() : encode($series['name'])).'</b>';
								if($series['finished']) {
									$h .= ' '.\Asset::icon('lock-fill');
								}

								switch($series['use']) {

									case Series::BED :
										if($series['bed_length']) {
											$h .= '<span class="color-muted"> / '.s("{value}\u{00A0}mL", $series['bed_length']).'</span>';
										}
										break;

									case Series::BLOCK :
										if($series['block_area']) {
											$h .= '<span class="color-muted"> / '.s("{value} m²", $series['block_area']).'</span>';
										}
										break;

								}
							$h .= '</th>';
						$h .= '</tr>';

					foreach($cultivations as $cultivation) {

						$h .= '<tr class="'.($cultivation['errors'] ? 'csv-error' : '').'">';

							$h .= '<td class="td-min-content text-center">';
								if(
									$cultivation['ePlant']->notEmpty() and
									$cultivation['ignore'] === FALSE
								) {
									$h .= \plant\PlantUi::getVignette($cultivation['ePlant'], '2rem');
								} else {
									$h .= '<span class="color-danger">'.\Asset::icon('exclamation-triangle').'</span>';
								}
							$h .= '</td>';
							$h .= '<td style="max-width: 15rem">';

								if($cultivation['ePlant']->notEmpty()) {

									$h .= encode($cultivation['ePlant']['name']);

									if($cultivation['ignore']) {
										$h .= '<br/><span class="color-danger">'.s("Culture pérenne non importée").'</span>';
									} else if($cultivation['varieties']) {

										$varieties = [];

										foreach($cultivation['varieties'] as ['variety' => $variety, 'eVariety' => $eVariety, 'part' => $part]) {

											if($eVariety->empty()) {
												$text = \Asset::icon('exclamation-triangle').' '.encode($variety);
											} else {
												$text = encode($eVariety['name']);
											}

											switch($cultivation['varieties_unit']) {

												case Cultivation::PERCENT :
													if((float)$part !== 100.0) {
														$text .= ' '.\util\TextUi::pc($part, 2);
													}
													break;

												case Cultivation::LENGTH :
													if($part !== $series['bed_length']) {
														$text .= ' <small>'.s("{value}\u{00A0}mL", $part).'</small>';
													}
													break;

											}

											$varieties[] = $text;

										}

										$h .= '<br/><small class="color-muted">'.implode(' / ', $varieties).'</small>';

									}

								} else if($cultivation['species'] === NULL) {
									$h .= \util\TextUi::none();
								} else {
									$h .= '<span class="color-danger">'.encode($cultivation['species']).'</span>';
								}

							$h .= '</td>';
							$h .= '<td>';
								$h .= match($series['mode']) {
									Series::GREENHOUSE => \Asset::icon('greenhouse'),
									Series::MIX => \Asset::icon('mix'),
									default => ''
								};
							$h .= '</td>';
							$h .= '<td>';
								$h .= $series['season'];
							$h .= '</td>';
							$h .= '<td>';
							$h .= match($cultivation['planting_type']) {
								Cultivation::SOWING => s("Semis direct"),
								Cultivation::YOUNG_PLANT_BOUGHT => s("Plant acheté"),
								Cultivation::YOUNG_PLANT => s("Plant autoproduit"),
								default => ''
							};
							$h .= '</td>';
							$h .= '<td>';

							switch($cultivation['planting_type']) {

								case Cultivation::SOWING :
									$eAction = $cAction[ACTION_SEMIS_DIRECT];
									$h .= '<span class="color-action" style="--action-color: '.$eAction['color'].'">'.$this->getImportDate($cultivation['sowing_date']).'</span>';
									break;

								case Cultivation::YOUNG_PLANT :
									$eAction = $cAction[ACTION_SEMIS_PEPINIERE];
									$h .= '<span class="color-action" style="--action-color: '.$eAction['color'].'">'.$this->getImportDate($cultivation['sowing_date']).'</span>';
									break;

							}

							$h .= '</td>';
							$h .= '<td>';

							switch($cultivation['planting_type']) {

								case Cultivation::YOUNG_PLANT_BOUGHT :
								case Cultivation::YOUNG_PLANT :
									$eAction = $cAction[ACTION_PLANTATION];
									$h .= '<span class="color-action" style="--action-color: '.$eAction['color'].'">'.$this->getImportDate($cultivation['planting_date']).'</span>';
									break;

							}

							$h .= '</td>';
							$h .= '<td>';

							if($cultivation['first_harvest_date'] or $cultivation['last_harvest_date']) {

								$eAction = $cAction[ACTION_RECOLTE];

								$h .= '<span class="color-action" style="--action-color: '.$eAction['color'].'">';
								if($cultivation['first_harvest_date'] === $cultivation['last_harvest_date']) {
									$h .= $this->getImportDate($cultivation['first_harvest_date']);
								} else {
									$h .= s("{first} → {last}", [
										'first' => $this->getImportDate($cultivation['first_harvest_date']),
										'last' => $this->getImportDate($cultivation['last_harvest_date'])
									]);
								}
								$h .= '</span>';

							}

							if(in_array($cultivation['harvest_unit'], Cultivation::model()->getPropertyEnum('mainUnit'))) {
								$unit = CultivationUi::p('mainUnit')->values[$cultivation['harvest_unit']];
							} else {
								$unit = '<span class="color-danger">'.\Asset::icon('exclamation-triangle').' '.encode($cultivation['harvest_unit']).'</span>';
							}

							$harvests = NULL;

							if($series['use'] === Series::BED and $cultivation['yield_expected_length']) {
								$harvests = s("Attendu {value} {unit} / mL", ['value' => \util\TextUi::number($cultivation['yield_expected_length'], NULL), 'unit' => $unit]);
							} else if($cultivation['yield_expected_area']) {
								$harvests = s("Attendu {value} {unit} / m²", ['value' => \util\TextUi::number($cultivation['yield_expected_area'], NULL), 'unit' => $unit]);
							} else if($cultivation['harvest_unit']) {
								$harvests = s("Unité de récolte {value}", '<u>'.$unit.'</u>');
							}

							if($harvests) {

								$h .= '<br/><small>'.$harvests.'</small>';

							}

							$h .= '</td>';
							$h .= '<td style="font-size: 0.8rem">';

								$list = [];

								switch($series['use']) {

									case Series::BED :
										if($cultivation['bed_density']) {
											$list[] = s("{value} / m²", \util\TextUi::number($cultivation['bed_density'], NULL));
										}
										if($cultivation['bed_rows']) {
											$list[] = p("{value} rang", "{value} rangs", $cultivation['bed_rows']);
										}
										if($cultivation['bed_spacing_plants']) {
											$list[] = s("{value} cm sur le rang", \util\TextUi::number($cultivation['bed_spacing_plants'], NULL));
										}
										break;

									case Series::BLOCK :
										if($cultivation['block_density']) {
											$list[] = s("{value} / m²", \util\TextUi::number($cultivation['block_density'], NULL));
										}
										if($cultivation['block_spacing_rows']) {
											$list[] = s("{value} cm entre rangs", \util\TextUi::number($cultivation['block_spacing_rows'], NULL));
										}
										if($cultivation['block_spacing_plants']) {
											$list[] = s("{value} cm sur le rang", \util\TextUi::number($cultivation['block_spacing_plants'], NULL));
										}
										break;

								}

								if(in_array($cultivation['planting_type'], [Cultivation::SOWING, Cultivation::YOUNG_PLANT])) {

									if($cultivation['seeds_per_hole']) {
										$list[] = match($cultivation['planting_type']) {
											Cultivation::SOWING => p("{value} graine / trou", "{value} graines / trou", $cultivation['seeds_per_hole']),
											Cultivation::YOUNG_PLANT => p("{value} graine / plant", "{value} graines / plant", $cultivation['seeds_per_hole'])
										};
									}

								}

								if($cultivation['young_plants_tray']) {

									if($cultivation['eTool']->notEmpty()) {
										$list[] = encode($cultivation['eTool']['name']);
									} else {
										$list[] = \Asset::icon('exclamation-triangle').' '.encode($cultivation['young_plants_tray']).' '.($cultivation['young_plants_tray_size'] ? '('.p("{value} trou", "{value} trous", $cultivation['young_plants_tray_size']).')' : '');
									}

								}

								if(count($list) > 1) {
									$h .= '<ul class="mb-0">';
										$h .= '<li>'.implode('</li><li>', $list).'</li>';
									$h .= '</ul>';
								} else if(count($list) === 1) {
									$h .= $list[0];
								}

							$h .= '</td>';

						$h .= '</tr>';

						if($cultivation['errors']) {

							$errors = [
								'speciesEmpty' => s("L'espèce n'est pas indiquée dans le fichier CSV"),
								'speciesDuplicate' => s("Vous ne pouvez pas avoir deux lignes de la même espèce dans une même série"),
								'modeInvalid' => s("Le mode de culture est incorrect dans le fichier CSV ({value})", implode(', ', Series::model()->getPropertyEnum('mode'))),
								'useInvalid' => s("L'utilisation du sol peut être <i>bed</i> pour des planches ou <i>block</i> en surface libre"),
								'seedlingInvalid' => s("Le mode d'implantation est incorrect dans le fichier CSV ({value})", implode(', ', Cultivation::model()->getPropertyEnum('seedling'))),
								'sowingDateFormat' => s("Indiquez une date de semis qui existe, au format AAAA-MM-JJ ou JJ/MM/AAAA, dans le fichier CSV"),
								'plantingDateFormat' => s("Indiquez une date de plantation qui existe, au format AAAA-MM-JJ ou JJ/MM/AAAA, dans le fichier CSV"),
								'firstHarvestDateFormat' => s("Indiquez une date de début de récolte qui existe, au format AAAA-MM-JJ ou JJ/MM/AAAA, dans le fichier CSV"),
								'lastHarvestDateFormat' => s("Indiquez une date de fin de récolte qui existe, au format AAAA-MM-JJ ou JJ/MM/AAAA, dans le fichier CSV"),
								'harvestDateConsistency' => s("La date de début de récolte ne peut pas être supérieure à la date de fin de récolte dans le fichier CSV"),
								'harvestDateSeason' => s("Prévoyez la récolte pendant l'année de la saison de la série, l'année précédente ou l'année suivante."),
								'harvestDateSpan' => s("Vous ne pouvez pas prévoir la récolte sur plus de deux ans."),
								'harvestDateNull' => s("La date de début ou de fin de récolte est manquante"),
								'harvestUnitEmpty' => s("Il manque l'unité de récolte dans le fichier CSV ({value})", implode(', ', Cultivation::model()->getPropertyEnum('mainUnit'))),
								'varietyParts' => s("Le total des variétés doit faire 100 %"),
								'varietyPartZero' => s("Chaque variété doit occuper une part de la série"),
								'varietyDuplicate' => s("Indiquez chaque variété une seule fois pour cette culture"),
								'varietyName' => s("Le nom d'une variété à créer fait de {min} à {max} caractères", ['min' => \plant\Variety::model()->getPropertyRange('name')[0], 'max' => \plant\Variety::model()->getPropertyRange('name')[1]]),
								'bedSpacing' => s("Vous ne pouvez pas indiquer à la fois une densité et un nombre de rangs ou un espacement sur le rang"),
								'blockSpacing' => s("Vous ne pouvez pas à la fois indiquer une densité et des espacements sur le rang ou entre rangs"),
							];

							$h .= '<tr>';
								$h .= '<td colspan="9">';
									$h .= '<ul class="mb-0 color-danger">';
										foreach($cultivation['errors'] as $error) {
											$h .= '<li>'.$errors[$error].'</li>';
										}
									$h .= '</ul>';
								$h .= '</td>';
							$h .= '</tr>';

						}

					}

					$h .= '</tbody>';

				}

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/** Une date du fichier, ou son texte tel quel quand ce n'en est pas une : le montrer découpé ferait lire une autre date. */
	private function getImportDate(?string $date): string {

		if($date === NULL) {
			return '?';
		}

		if(\Filter::check('date', $date)) {
			return \util\DateUi::numeric($date);
		}

		return '<span class="color-danger">'.\Asset::icon('exclamation-triangle').' '.encode($date).'</span>';

	}

	/** Les colonnes de l'import d'un plan de culture au format de {siteName}, présentées par une leçon de l'aide (`{{colonnes:…}}`). */
	public static function getImportSeriesDataList(\structure\Structure $eStructure): array {

		$list = [
			[
				s("Saison").' '.\util\FormUi::asterisk(),
				'season',
				s("La saison à laquelle intégrer cette culture"),
				2024
			],
			[
				s("Numéro de série"),
				'series_id',
				s("Les cultures avec un numéro de série identique seront rassemblées dans la même série et traitées comme des associations de culture"),
				123
			],
			[
				s("Nom de la série").' '.\util\FormUi::asterisk(),
				'series_name',
				s("Le nom de la série pour cette culture"),
				s("Carotte primeur")
			],
			[
				s("Mode de culture").' '.\util\FormUi::asterisk(),
				'mode',
				s("Les valeurs possibles :").
				'<ul>'.
				'<li>'.s("{value} → plein-champ", '<span class="util-literal">'.Series::OPEN_FIELD.'</span>').'</li>'.
				'<li>'.s("{value} → sous abri", '<span class="util-literal">'.Series::GREENHOUSE.'</span>').'</li>'.
				'<li>'.s("{value} → mixte", '<span class="util-literal">'.Series::MIX.'</span>').'</li>'.
				'</ul>',
				'open-field'
			],
			[
				s("Utilisation du sol").' '.\util\FormUi::asterisk(),
				'use',
				s("Les valeurs possibles :").
				'<ul>'.
				'<li>'.s("{value} → Culture sur planches", '<span class="util-literal">'.Series::BED.'</span>').'</li>'.
				'<li>'.s("{value} → Culture sur surface libre", '<span class="util-literal">'.Series::BLOCK.'</span>').'</li>'.
				'</ul>',
				'bed'
			],
			[
				s("Espèce").' '.\util\FormUi::asterisk(),
				'species',
				s("Le nom de l'espèce doit correspondre à <link>une espèce existante de votre ferme</link>, seules les espèces annuelles sont acceptées.", ['link' => $eStructure->empty() ? NULL : '<a href="'.\plant\PlantUi::urlManage($eStructure).'">']),
				s("Carotte")
			],
			[
				s("Implantation").' '.\util\FormUi::asterisk(),
				'planting_type',
				s("Les valeurs possibles :").
				'<ul>'.
				'<li>'.s("{value} → semis direct", '<span class="util-literal">'.Cultivation::SOWING.'</span>').'</li>'.
				'<li>'.s("{value} → plant autoproduit", '<span class="util-literal">'.Cultivation::YOUNG_PLANT.'</span>').'</li>'.
				'<li>'.s("{value} → plant acheté", '<span class="util-literal">'.Cultivation::YOUNG_PLANT_BOUGHT.'</span>').'</li>'.
				'</ul>',
				'young-plant'
			],
			[
				s("Nombre de graines par trou"),
				'seeds_per_hole',
				s("Pour un semis direct ou un plant autoproduit"),
				3
			],
			[
				s("Plateau de semis"),
				'young_plants_tray',
				s("Seulement pour un plant autoproduit. Le plateau doit exister dans le <link>matériel de votre ferme</link>.", ['link' => $eStructure->empty() ? NULL : '<a href="/work/tool:manage?structure='.$eStructure['id'].'">']),
				s("Plaque de 150")
			],
			[
				s("Date de semis"),
				'sowing_date',
				s("Pour un semis direct ou un plant autoproduit, au format AAAA-MM-JJ ou JJ/MM/AAAA"),
				'2024-01-25'
			],
			[
				s("Date de plantation"),
				'planting_date',
				s("Pour un plant autoproduit ou acheté, au format AAAA-MM-JJ ou JJ/MM/AAAA"),
				'2024-03-05'
			],
			[
				s("Début de récolte"),
				'first_harvest_date',
				s("Format AAAA-MM-JJ ou JJ/MM/AAAA"),
				'2024-05-15'
			],
			[
				s("Fin de récolte"),
				'last_harvest_date',
				s("Format AAAA-MM-JJ ou JJ/MM/AAAA"),
				'2024-06-15'
			],
			[
				s("Objectif de surface en m²"),
				'block_area',
				s("Pour une culture sur surface libre"),
				'100'
			],
			[
				s("Densité d'implantation par m²"),
				'block_density',
				s("Seulement pour une culture sur surface libre, sans <pre>block_spacing_rows</pre> ni <pre>block_spacing_plants</pre>"),
				'500'
			],
			[
				s("Espacement entre les rangs en cm"),
				'block_spacing_rows',
				s("Seulement pour une culture sur surface libre, sans <pre>block_density</pre>"),
				'40'
			],
			[
				s("Espacement sur le rang en cm"),
				'block_spacing_plants',
				s("Seulement pour une culture sur surface libre, sans <pre>block_density</pre>"),
				'15'
			],
			[
				s("Objectif de longueur de planches en mL"),
				'bed_length',
				s("Pour une culture sur planches"),
				'100'
			],
			[
				s("Densité d'implantation par m²"),
				'bed_density',
				s("Seulement pour une culture sur planches, sans <pre>bed_rows</pre> ni <pre>bed_spacing_plants</pre>"),
				'500'
			],
			[
				s("Nombre de rangs par planche"),
				'bed_rows',
				s("Seulement pour une culture sur planches, sans <pre>bed_density</pre>"),
				'3'
			],
			[
				s("Espacement sur le rang en cm"),
				'bed_spacing_plants',
				s("Seulement pour une culture sur planches, sans <pre>bed_density</pre>"),
				'15'
			],
			[
				s("Série clôturée"),
				'finished',
				s("<example>yes</example> si la série est clôturée, <example>no</example> sinon", ['example' => '<span class="util-literal">']),
				'false'
			],
			[
				s("Unité de récolte"),
				'harvest_unit',
				s("Les valeurs possibles :").
				'<ul>'.
				'<li>'.s("{value} → au kg", '<span class="util-literal">'.Cultivation::KG.'</span>').'</li>'.
				'<li>'.s("{value} → à la pièce", '<span class="util-literal">'.Cultivation::UNIT.'</span>').'</li>'.
				'<li>'.s("{value} → à la botte", '<span class="util-literal">'.Cultivation::BUNCH.'</span>').'</li>'.
				'</ul>',
				'bunch'
			],
			[
				s("Objectif de rendement par m²"),
				'yield_expected_area',
				s("Le rendement attendu pour cette culture en fonction de l'unité de récolte choisie"),
				'3.5'
			],
			[
				s("Nom de la variété"),
				'variety_name',
				s("Une variété utilisée pour cette culture. Il est possible d'enchainer les colonnes <i>variety_name</i> et <i>variety_part</i> autant de fois que nécessaire dans le fichier CSV à importer."),
				'Andine cornue'
			],
			[
				s("Fréquence de la variété en %"),
				'variety_part',
				s("La part de la variété dans la culture. La somme des variétés doit être égale à 100."),
				'25'
			],
		];

		return $list;

	}

}
?>
