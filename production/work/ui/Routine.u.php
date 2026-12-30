<?php
namespace work;

class RoutineUi {

	public function __construct() {

		\Asset::css('work', 'routine.css');
		\Asset::js('work', 'routine.js');

	}

	public static function list(): array {

		\Asset::css('work', 'routine.css');

		return [
			'fertilizer' => [
				'name' => s("Intrant"),
				'label' => s("Composition"),
				'summary' => fn() => '',
				'td' => fn(Tool $eTool) => self::getTdFertilizer($eTool),
				'th' => fn() => self::getThFertilizer(),
				'field' => function($form, Tool $eTool) {
					$default = $eTool['routineName'] === 'fertilizer' ? $eTool['routineValue'] : NULL;
					return new RoutineUi()->getFieldFertilizer($form, 'routineValue', $default);
				},
				'nameField' => s("Nom de l'intrant"),
				'nameInField' => FALSE,
				'pageTitle' => fn(\structure\Structure $eStructure) => s("Les intrants de {value}", $eStructure['name']),
				'title' => s("Intrants"),
				'nothing' => s("Vous n'avez pas encore ajouté d'intrant."),
				'createButton' => s("Nouvel intrant"),
				'createTitle' => s("Ajouter un nouvel intrant"),
				'updateTitle' => s("Modifier l'intrant"),
				'deleteConfirm' => s("Supprimer cet intrant ?"),
				'dropdownUpdate' => s("Modifier l'intrant"),
				'dropdownDisable' => s("Ne plus utiliser l'intrant"),
				'dropdownEnable' => s("Réutiliser l'intrant"),
				'dropdownDelete' => s("Supprimer l'intrant"),
				'convertButton' => s("C'est un intrant"),
				'tabActive' => s("Intrants utilisés"),
				'tabInactive' => s("Intrants inutilisés"),
				'empty' => s("Vous n'avez pas encore ajouté d'intrant."),
			],
			'phyto' => [
				'name' => s("Produit phytosanitaire"),
				'label' => NULL,
				'summary' => fn(Tool $eTool) => encode($eTool['routineValue']['functions'] ?? ''),
				'list' => fn(\Collection $cTool) => new RoutineUi()->getListPhyto($cTool),
				'field' => fn($form, Tool $eTool) => new RoutineUi()->getFieldPhyto($form, $eTool),
				'nameField' => s("Nom du produit"),
				'nameInField' => TRUE, // Le nom vient du catalogue, ou se saisit à côté de lui
				'pageTitle' => fn(\structure\Structure $eStructure) => s("Produits phytosanitaires · {value}", $eStructure['name']),
				'title' => s("Produits de traitement"),
				'nothing' => s("Vous n'utilisez pas encore de produit phytosanitaire dans votre ferme."),
				'createButton' => s("Nouveau produit"),
				'createTitle' => s("Ajouter un produit phytosanitaire"),
				'updateTitle' => s("Modifier le produit phytosanitaire"),
				'deleteConfirm' => s("Supprimer ce produit phytosanitaire ?"),
				'dropdownUpdate' => s("Modifier le produit"),
				'dropdownDisable' => s("Ne plus utiliser le produit"),
				'dropdownEnable' => s("Réutiliser le produit"),
				'dropdownDelete' => s("Supprimer le produit"),
				'convertButton' => s("C'est un produit phytosanitaire"),
				'tabActive' => s("Produits utilisés"),
				'tabInactive' => s("Produits inutilisés"),
				'empty' => s("Vous n'utilisez plus aucun produit phytosanitaire."),
			],
			'sprayer' => [
				'name' => s("Pulvérisateur"),
				'label' => s("Contenance de la cuve"),
				'summary' => fn(Tool $eTool) => s("Cuve de {value} L", \util\TextUi::number($eTool['routineValue']['capacity'], NULL)),
				'field' => function($form, Tool $eTool) {
					$default = $eTool['routineName'] === 'sprayer' ? $eTool['routineValue'] : NULL;
					return new RoutineUi()->getFieldSprayer($form, 'routineValue', $default);
				},
			],
			'tray' => [
				'name' => s("Plateau de semis"),
				'label' => NULL,
				'summary' => fn(Tool $eTool) => new RoutineUi()->getSummaryTray($eTool),
				'field' => function($form, Tool $eTool) {
					$default = $eTool['routineName'] === 'tray' ? $eTool['routineValue'] : NULL;
					return new RoutineUi()->getFieldTray($form, 'routineValue', $default);
				},
			]
		];

	}

	public static function get(string $name): array {

		return self::list()[$name] ?? throw new \Exception('Unknown routine "'.$name.'"');

	}

	public static function getProperty(string $name, string $property): mixed {

		return self::get($name)[$property] ?? throw new \Exception('Unknown property "'.$name.'" for routine "'.$name.'"');

	}

	/**
	 * `$withChoice` dessine le choix du type même sans type retenu, pour une intervention déjà choisie à l'ouverture.
	 */
	public function getRoutinesGroup(\util\FormUi $form, Tool $eTool, array $routines, bool $withChoice = FALSE): string {

		$h = '<div data-ref="routines" data-structure="'.$eTool['structure']['id'].'">';
			if($eTool['routineName'] !== NULL or $withChoice) {
				$h .= $this->getFields($routines, $eTool);
			}
		$h .= '</div>';

		return $h;

	}

	public function getFields(array $routines, Tool $eTool): string {

		$eTool->expects(['routineName', 'routineValue']);

		$isStandalone = (array_intersect(array_keys(RoutineLib::getByStandalone(TRUE)), $routines) !== []);

		if($isStandalone) {

			if(count($routines) > 1) {
				throw new \Exception('Only one standalone routine expected');
			} else {
				return $this->getField(new \util\FormUi(), first($routines), $eTool, TRUE);
			}

		} else if($routines) {

			$form = new \util\FormUi();

			$values = [];
			foreach($routines as $routineName) {
				$values[$routineName] = encode(self::getProperty($routineName, 'name'));
			}

			// « Autre » poste une valeur vide, comme l'option vide de la liste qu'il remplace
			$values[''] = s("Autre");

			$h = $form->group(
				s("Type de matériel"),
				$form->segments('routineName', $values, $eTool['routineName'], [
					'callbackRadioAttributes' => fn() => ['onchange' => 'Routine.select(this)']
				])
			);

			foreach($routines as $routineName) {
				$h .= '<div data-ref="routine-'.$routineName.'" class="'.($eTool['routineName'] === $routineName ? '' : 'hide').'">';
					$h .= $this->getField($form, $routineName, $eTool, FALSE);
				$h .= '</div>';
			}

			return $h;

		} else {
			return '';
		}

	}

	/**
	 * Un type autonome, produit de traitement ou intrant, pose lui-même sa valeur (`$withValue`) par un bouton radio
	 * caché. Les autres la reçoivent du choix du type, dont un second bouton du même nom rejoindrait le groupe.
	 */
	protected function getField(\util\FormUi $form, string $routineName, Tool $eTool, bool $withValue): string {

		$properties = self::get($routineName);
		$field = $properties['field']($form, $eTool);

		$h = '';

		if($field) {

			if($withValue) {
				$h .= $form->inputRadio('routineName', $routineName, selectedValue: $eTool['routineName'], attributes: ['class' => 'hide']);
			}

			// Un champ sans libellé pose lui-même ses groupes.
			if($properties['label'] === NULL) {
				$h .= $field;
			} else {
				$h .= $form->group(
					$properties['label'],
					$field
				);
			}

		}

		return $h;

	}

	public function getFieldSprayer(\util\FormUi $form, string $field, ?array $default): string {

		$default ??= [];

		return $form->inputGroup(
			$form->number($field.'[capacity]', $default['capacity'] ?? '', ['min' => 0.1, 'step' => 0.1]).
			$form->unit(s("L"))
		);

	}

	/**
	 * Le produit se cherche dans le catalogue E-Phy. Une fois choisi, ce que dit le catalogue se lit
	 * et ce qui dépend de la structure se saisit. Un produit absent du catalogue se saisit à la main.
	 * Le champ se réécrit en entier à chaque choix (Tool.phytoRefresh).
	 */
	public function getFieldPhyto(\util\FormUi $form, Tool $eTool): string {

		$eTool->expects(['structure', 'name', 'ePhyto', 'cPhytoUsage', 'phytoManual', 'phytoQuery', 'phytoReprise', 'phytoTasks', 'phytoTasksKept', 'eToolPhytoSame']);

		$value = ($eTool['routineName'] === 'phyto') ? $eTool['routineValue'] : [];
		$ePhyto = $eTool['ePhyto'];
		$eToolSame = $eTool['eToolPhytoSame'];

		if($eTool['phytoReprise']) {
			$h = '<div id="tool-phyto" data-structure="'.$eTool['structure']['id'].'" data-tool="'.$eTool['id'].'">';
			if($eTool['phytoTasks'] > 0 and $eTool['phytoTasksKept'] > 0) {
				$h .= '<p>'.p("{value} traitement recevra ce produit.", "{value} traitements recevront ce produit.", $eTool['phytoTasks']).' '.p("Ce produit restera dans le matériel de {value} autre intervention.", "Ce produit restera dans le matériel de {value} autres interventions.", $eTool['phytoTasksKept']).'</p>';
			} else if($eTool['phytoTasks'] > 0) {
				$h .= '<p>'.p("{value} traitement recevra ce produit.", "{value} traitements recevront ce produit.", $eTool['phytoTasks']).'</p>';
			} else if($eTool['phytoTasksKept'] > 0) {
				$h .= '<p>'.p("Ce produit restera dans le matériel de {value} intervention.", "Ce produit restera dans le matériel de {value} interventions.", $eTool['phytoTasksKept']).'</p>';
			}
		} else {
			$h = '<div id="tool-phyto" data-structure="'.$eTool['structure']['id'].'">';
		}

		if($ePhyto->empty() and $eTool['phytoManual'] === FALSE) {

			$h .= $form->group(
				s("Produit"),
				$this->getPhytoSearch($form, $eTool).
				'<div class="text-end"><a onclick="Routine.phytoRefresh(this, {manual: 1})" class="util-annotation">'.s("Saisir un produit absent du catalogue E-Phy").'</a></div>'
			);

			$h .= '</div>';

			return $h;

		}

		if($ePhyto->notEmpty()) {

			$h .= $form->hidden('name', $eTool['name'] ?: $ePhyto->getDisplayName());
			$h .= $form->hidden('routineValue[amm]', $ePhyto['amm']);

			$picked = '<div>';
				$picked .= '<b>'.encode($ePhyto->getDisplayName()).'</b> ';
				$picked .= '<a onclick="Routine.phytoRefresh(this, {})" class="util-annotation">'.s("changer").'</a>';
			$picked .= '</div>';
			$picked .= '<div class="util-annotation">'.implode(' · ', self::getPhytoFacts($ePhyto['amm'], $ePhyto['functions'], $ePhyto['formulation'], $ePhyto['organic'])).'</div>';

			if($eToolSame->notEmpty()) {
				$picked .= '<div class="mt-1">'.s("{value} est déjà dans vos produits", encode($eToolSame['name'])).'</div>';
			}

			$h .= $form->group(s("Produit"), $picked);

			// Le produit déjà enregistré garde sa dose, que reçoivent les traitements (ToolLib::update()).
			if($eToolSame->notEmpty()) {

				foreach(['dose', 'unit', 'water'] as $key) {
					$h .= $form->hidden('routineValue['.$key.']', $eToolSame['routineValue'][$key]);
				}

				$h .= '</div>';

				return $h;

			}

			if($eTool['cPhytoUsage']->notEmpty()) {
				$h .= $form->group(s("Doses autorisées sur vos cultures"), $this->getPhytoUsages($eTool['cPhytoUsage']));
			}

		} else {

			$h .= $form->group(
				s("Nom du produit").\util\FormUi::asterisk(),
				$form->text('name', $eTool['name']).
				'<div class="text-end"><a onclick="Routine.phytoRefresh(this, {})" class="util-annotation">'.s("Chercher dans le catalogue E-Phy").'</a></div>',
				['data-wrapper' => 'name']
			);

		}

		$units = array_combine(RoutineLib::PHYTO_UNITS, RoutineLib::PHYTO_UNITS);

		$h .= $form->group(
			s("Dose par défaut").\util\FormUi::asterisk(),
			$form->inputGroup(
				$form->number('routineValue[dose]', $value['dose'] ?? '', ['min' => 0.001, 'step' => 0.0001]).
				$form->select('routineValue[unit]', $units, $value['unit'] ?? RoutineLib::PHYTO_UNITS[0], ['required' => TRUE]),
				['class' => 'routine-phyto-dose']
			),
			['data-wrapper' => 'routineValue']
		);

		if($ePhyto->empty() or $ePhyto->isReadyToUse() === FALSE) {

			$h .= $form->group(
				s("Volume de bouillie par défaut"),
				$form->inputGroup(
					$form->number('routineValue[water]', $value['water'] ?? '', ['min' => 1, 'step' => 1]).
					$form->unit(s("L/ha"))
				)
			);

		}

		$h .= '</div>';

		return $h;

	}

	protected function getPhytoSearch(\util\FormUi $form, Tool $eTool): string {

		\Asset::js('work', 'routine.js');

		$attributes = [
			'placeholder' => s("Nom commercial ou numéro d'AMM"),
			'data-phyto-search' => 1
		];

		// Une recherche déjà tapée s'ouvre sur ses résultats : l'autocomplétion interroge à la prise de focus.
		if($eTool['phytoQuery'] !== NULL) {
			$attributes['data-phyto-query'] = $eTool['phytoQuery'];
			$attributes['onrender'] = 'AutocompleteField.start(this); Routine.phytoQuery(this);';
		}

		[
			'query' => $query,
			'results' => $results
		] = $form->autocomplete(
			'phyto',
			'/work/tool:queryPhyto',
			['structure' => $eTool['structure']['id']],
			NULL,
			[],
			FALSE,
			FALSE,
			$attributes
		);

		return $form->inputGroup($form->addon(\Asset::icon('search')).$query).$results;

	}

	/**
	 * Une AMM que le catalogue ne porte plus a été retirée, et le délai pour écouler le stock est
	 * passé. Rien pour un produit saisi hors catalogue, qui n'a pas d'AMM.
	 */
	public static function getPhytoWithdrawn(?string $amm, \reference\Phyto $ePhyto): ?string {

		if($amm === NULL) {
			return NULL;
		}

		if($ePhyto->empty()) {
			return s("AMM retirée");
		}

		return match($ePhyto['status']) {
			\reference\Phyto::AUTHORIZED => NULL,
			\reference\Phyto::WITHDRAWN => ($ePhyto['usableUntil'] === NULL) ? s("AMM retirée") : s("AMM retirée, utilisable jusqu'au {value}", \util\DateUi::numeric($ePhyto['usableUntil'], \util\DateUi::DATE))
		};

	}

	public static function getPhytoManualAutocomplete(string $query): array {

		return [
			'class' => 'autocomplete-link',
			'value' => 'manual',
			'itemHtml' => \Asset::icon('pencil').'<div>'.s("Saisir « {value} » hors catalogue", encode($query)).'</div>',
			'itemText' => $query
		];

	}

	public static function getPhytoAutocomplete(\reference\Phyto $ePhyto): array {

		$withdrawn = self::getPhytoWithdrawn($ePhyto['amm'], $ePhyto);

		$item = '<div>';
			$item .= '<div>'.encode($ePhyto->getDisplayName()).'</div>';
			$item .= '<div class="util-annotation">'.implode(' · ', self::getPhytoFacts($ePhyto['amm'], $ePhyto['functions'], $ePhyto['formulation'], $ePhyto['organic'])).'</div>';
			if($ePhyto['otherNames']) {
				$item .= '<div class="util-annotation">'.s("Aussi vendu sous {value}", encode(implode(', ', $ePhyto['otherNames']))).'</div>';
			}
			if($withdrawn !== NULL) {
				$item .= '<div class="util-annotation color-warning">'.$withdrawn.'</div>';
			}
		$item .= '</div>';

		return [
			'value' => $ePhyto['amm'],
			'itemHtml' => $item,
			'itemText' => $ePhyto->getDisplayName()
		];

	}

	public static function getPhytoFacts(?string $amm, ?string $functions, ?string $formulation, bool $organic): array {

		$facts = [];

		if($amm !== NULL) {
			$facts[] = s("AMM {value}", $amm);
		}

		if($functions !== NULL) {
			$facts[] = encode($functions);
		}

		if($formulation !== NULL) {
			$facts[] = encode($formulation);
		}

		if($organic) {
			$facts[] = \structure\StructureUi::getOrganicLogo(\structure\Structure::YES, '1rem');
		}

		return $facts;

	}

	/**
	 * Une ligne par usage, une culture à plusieurs usages en groupe (`util-table-group`, ses usages suivants en
	 * `util-table-group-sub`) : une bande et un filet par culture, que l'alternance des lignes ne coupe pas.
	 * `$cPhytoUsageOther`, quand la fiche cherche une espèce, porte les autres cultures, sous « Aussi sur ».
	 * `$znt` et `$applications` à FALSE taisent les zones non traitées et les applications des lignes,
	 * que la fiche dit une fois en tête quand tous les usages fixent les mêmes. Sous 768 px, chaque usage se lit en rang,
	 * comme dans la liste des produits (`toolbox\CatalogUi::getProducts()`) : la culture au-dessus de sa cible, la dose et
	 * le délai à côté, sous leurs intitulés, que la tête garde une fois.
	 */
	public function getPhytoUsages(\Collection $cPhytoUsage, bool $plants = FALSE, \Collection $cPhytoUsageOther = new \Collection(), bool $znt = TRUE, bool $applications = TRUE): string {

		$h = '<div class="util-table util-table-stack util-table-stack-headed util-list-cards routine-phyto-usages">';

			$h .= '<div class="util-table-head routine-phyto-usages-head">';
				$h .= '<div class="util-table-stack-headed-subject routine-phyto-usages-crop">'.s("Culture").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Contre").'</div>';
				$h .= '<div class="text-end routine-phyto-usages-dose">'.s("Dose").'</div>';
				$h .= '<div class="text-end routine-phyto-usages-delay">'.s("Avant récolte").'</div>';
			$h .= '</div>';

			$h .= $this->getPhytoUsageRows($cPhytoUsage, $plants, $znt, $applications);

			if($cPhytoUsageOther->notEmpty()) {

				if($cPhytoUsage->notEmpty()) {
					$h .= '<div class="util-table-title">'.s("Aussi sur").'</div>';
				}

				$h .= $this->getPhytoUsageRows($cPhytoUsageOther, $plants, $znt, $applications);

			}

		$h .= '</div>';

		return $h;

	}

	protected function getPhytoUsageRows(\Collection $cPhytoUsage, bool $plants, bool $znt, bool $applications): string {

		// La culture de chaque ligne et de la suivante, lues avant la boucle : un groupe s'ouvre sur la
		// première de plusieurs lignes de la même culture.
		$crops = [];

		foreach($cPhytoUsage as $ePhytoUsage) {
			$crops[] = $ePhytoUsage['cropName'];
		}

		$h = '';
		$position = 0;

		foreach($cPhytoUsage as $ePhytoUsage) {

			$cropName = $crops[$position];
			$first = ($position === 0 or $crops[$position - 1] !== $cropName);
			$group = ($first and ($crops[$position + 1] ?? NULL) === $cropName);

			$position++;

			if($group) {
				$class = ' util-table-group';
			} else if($first) {
				$class = '';
			} else {
				$class = ' util-table-group-sub';
			}

			$h .= '<div class="util-table-row routine-phyto-usages-row'.$class.'">';
				$h .= '<div class="util-list-subject routine-phyto-usages-crop">';
					if($first) {
						$name = encode($cropName);
						if($plants) {
							$name .= '<div class="util-annotation">'.encode($this->getPhytoPlants($ePhytoUsage['cPlant'])).'</div>';
						}
						if($ePhytoUsage['cropPlant'] !== NULL and \plant\PlantUi::hasVignette($ePhytoUsage['cropPlant'])) {
							$h .= \main\DesignUi::getVignette('div', \plant\PlantUi::getVignette(new \plant\Plant(['fqn' => $ePhytoUsage['cropPlant']]), '1.25rem'), '<div>'.$name.'</div>');
						} else {
							$h .= $name;
						}
					}
				$h .= '</div>';
				$h .= '<div class="routine-phyto-usages-target">';
					$h .= encode(implode(', ', $ePhytoUsage['targets']));
					$h .= $this->getPhytoUsageConditions($ePhytoUsage, $znt, $applications);
				$h .= '</div>';
				$h .= '<div class="text-end routine-phyto-usages-dose">'.($ePhytoUsage['dose'] === NULL ? '' : self::getDose($ePhytoUsage['dose'], $ePhytoUsage['doseUnit'] ?? '')).'</div>';
				$h .= '<div class="text-end routine-phyto-usages-delay">'.($ePhytoUsage['harvestDelay'] === NULL ? '' : p("{value} jour", "{value} jours", $ePhytoUsage['harvestDelay'])).'</div>';
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * Sous la cible, en une ligne discrète, ce que l'usage impose en plus de sa dose et de son délai avant
	 * récolte : les zones non traitées, sauf `$znt` à FALSE, puis le nombre d'applications et leur écart,
	 * sauf `$applications` à FALSE. Rien de ce qu'E-Phy ne fixe pas.
	 */
	protected function getPhytoUsageConditions(\reference\PhytoUsage $ePhytoUsage, bool $znt, bool $applications): string {

		$conditions = array_filter([
			$znt ? self::getZnt($ePhytoUsage) : NULL,
			$applications ? self::getApplications($ePhytoUsage) : NULL,
		]);

		return ($conditions === []) ? '' : '<div class="util-annotation">'.implode(' · ', $conditions).'</div>';

	}

	/**
	 * Le nombre d'applications d'un usage et leur écart, NULL quand E-Phy ne fixe ni l'un ni l'autre.
	 * `$short` donne la forme écrite sous le libellé « Applications », qui ne redit pas le mot.
	 */
	public static function getApplications(\reference\PhytoUsage $ePhytoUsage, bool $short = FALSE): ?string {

		$unit = fn(string $value) => '<span class="util-unit">'.$value.'</span>';

		$max = $ePhytoUsage['applicationMax'];
		$interval = $ePhytoUsage['applicationInterval'];

		if($short) {
			$applications = array_filter([
				($max === NULL) ? NULL : s("{value} au plus", ['value' => $max]),
				// Une seule application n'a pas d'espacement à dire.
				($interval === NULL or $max === 1) ? NULL : s("espacées de {value} au moins", ['value' => $unit(p("{value} jour", "{value} jours", $interval))]),
			]);
		} else {
			$applications = array_filter([
				($max === NULL) ? NULL : s("{value} au plus", ['value' => $unit(p("{value} application", "{value} applications", $max))]),
				($interval === NULL) ? NULL : s("{value} d'écart au moins", ['value' => $unit(p("{value} jour", "{value} jours", $interval))]),
			]);
		}

		if($applications === []) {
			return NULL;
		}

		$text = implode($short ? ', ' : ' · ', $applications);

		return $short ? mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;

	}

	/**
	 * Une dose et son unité d'un seul tenant (« 20 kg/ha »). Plus large que sa colonne, elle passe à la ligne dans son
	 * unité, après la barre puis à ses espaces (« 2 L/ », puis « 100 m² »), et jamais entre le nombre et l'unité.
	 */
	public static function getDose(float $value, string $unit): string {

		$number = self::getDoseNumber($value);

		if($unit === '') {
			return $number;
		}

		// Le nombre entre dans le premier morceau : devant un bloc en ligne, une espace insécable laisse passer la coupe.
		$parts = explode('/', $number."\u{00A0}".$unit);
		$last = count($parts) - 1;

		$h = '<span class="util-unit-breakable">';
			foreach($parts as $position => $part) {
				$h .= ($position === 0) ? '' : '<wbr>';
				$h .= '<span class="util-unit-breakable">'.encode($part.(($position === $last) ? '' : '/')).'</span>';
			}
		$h .= '</span>';

		return $h;

	}

	/**
	 * Les zones non traitées d'un usage (« ZNT aquatique 5 m, arthropodes 5 m »), NULL quand E-Phy
	 * n'en fixe aucune. `$prefix` à FALSE les donne sans le sigle, sous un libellé qui le porte.
	 */
	public static function getZnt(\reference\PhytoUsage $ePhytoUsage, bool $prefix = TRUE): ?string {

		$water = $ePhytoUsage['zntWater'];
		$arthropods = $ePhytoUsage['zntArthropods'];
		$plants = $ePhytoUsage['zntPlants'];

		$meters = fn(int $value) => s("{value} m", $value);

		$znt = array_values(array_filter([
			($water === NULL) ? NULL : s("aquatique {value}", ['value' => $meters($water)]),
			($arthropods === NULL) ? NULL : s("arthropodes {value}", ['value' => $meters($arthropods)]),
			($plants === NULL) ? NULL : s("plantes {value}", ['value' => $meters($plants)]),
		]));

		if($znt === []) {
			return NULL;
		}

		if($prefix === FALSE) {
			$znt[0] = mb_strtoupper(mb_substr($znt[0], 0, 1)).mb_substr($znt[0], 1);
		}

		// Le nom et sa distance passent à la ligne ensemble : « 50 m » seul en tête de ligne ne dit pas de quelle zone il parle
		$znt = array_map(fn(string $value) => '<span class="util-unit">'.$value.'</span>', $znt);

		return $prefix ? s("ZNT {values}", ['values' => implode(', ', $znt)]) : implode(', ', $znt);

	}

	protected function getPhytoPlants(\Collection $cPlant): string {

		$names = array_values(array_unique($cPlant->getColumn('name')));
		usort($names, fn($a, $b) => strcmp(toFqn($a), toFqn($b)));

		foreach($names as $position => $name) {
			if($position > 0) {
				$names[$position] = mb_strtolower(mb_substr($name, 0, 1)).mb_substr($name, 1);
			}
		}

		return implode(', ', $names);

	}

	/**
	 * Au téléphone, un rang garde le nom du produit et sa dose, dont la tête dit le nom une fois, et ouvre le menu de sa
	 * roue : le reste se lit sur la fiche du produit, sa première entrée.
	 */
	public function getListPhyto(\Collection $cTool): string {

		$h = '<div class="util-table util-table-hover util-table-stack util-table-stack-compact util-table-stack-headed util-list-cards routine-phyto-list">';

			$h .= '<div class="util-table-head">';
				$h .= '<div class="util-table-stack-headed-subject">'.s("Nom").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("AMM").'</div>';
				$h .= '<div class="text-end">'.s("Dose par défaut").'</div>';
				$h .= '<div class="text-end util-table-stack-table-only">'.s("Bouillie").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Agriculture biologique").'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($cTool as $eTool) {

				$value = $eTool['routineValue'];

				$h .= '<div class="util-table-row util-table-row-open">';
					$h .= '<div class="util-list-subject">';
						$h .= '<a href="'.ToolUi::url($eTool).'" class="util-table-row-name">'.encode($eTool['name']).'</a>';
						if($value['functions'] !== NULL) {
							$h .= '<div class="util-annotation">'.encode($value['functions']).'</div>';
						}
						$withdrawn = self::getPhytoWithdrawn($value['amm'], $eTool['ePhyto']);
						if($withdrawn !== NULL) {
							$h .= '<div class="util-annotation color-warning">'.$withdrawn.'</div>';
						}
					$h .= '</div>';
					$h .= '<div class="util-table-stack-table-only">'.encode($value['amm'] ?? '').'</div>';
					$h .= '<div class="text-end util-table-stack-action util-table-stack-action-text">'.self::getPhytoDose($value['dose'], $value['unit']).'</div>';
					$h .= '<div class="text-end util-table-stack-table-only">';
						if($value['water'] !== NULL) {
							$h .= s("{value} L/ha", \util\TextUi::number($value['water'], NULL));
						} else if($value['readyToUse']) {
							$h .= '<span class="color-muted">'.s("Prêt à l'emploi").'</span>';
						}
					$h .= '</div>';
					$h .= '<div class="util-table-stack-table-only">'.($value['organic'] ? \structure\StructureUi::getOrganicLogo(\structure\Structure::YES, '1.5rem') : '').'</div>';
					$h .= '<div class="text-end util-table-stack-action">'.new ToolUi()->getDropdown($eTool, 'phyto', rowMenu: TRUE).'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le nombre d'une dose, jamais arrondi à moins de quatre décimales : le catalogue E-Phy en autorise à 0,0175 L/hL, que
	 * le formateur, arrêté à trois sans précision, écrirait « 0,018 », au-dessus de la dose autorisée.
	 */
	public static function getDoseNumber(float $value): string {

		$decimals = explode('.', (string)round($value, 4))[1] ?? '';

		return \util\TextUi::number($value, strlen($decimals));

	}

	public static function getPhytoDose(float $dose, string $unit): string {
		return self::getDoseNumber($dose).' '.encode($unit);
	}

	public function getSummaryTray(Tool $eTool): string {
		return p("{value} motte par plateau", "{value} mottes par plateau", $eTool['routineValue']['value']);
	}

	/**
	 * Les mottes, puis la taille du plateau, qui donne la place qu'il prend dans la pépinière.
	 */
	public function getFieldTray(\util\FormUi $form, string $field, ?array $default): string {

		$default ??= [];

		$h = $form->group(
			s("Nombre de mottes par plateau"),
			$form->inputGroup(
				$form->number($field.'[value]', $default['value'] ?? '', ['min' => 1]).
				$form->unit(s("mottes"))
			)
		);

		$h .= $form->group(
			s("Taille du plateau"),
			$form->inputGroup(
				$form->addon(s("longueur")).
				$form->number($field.'[length]', $default['length'] ?? Tool::TRAY_LENGTH_DEFAULT, ['min' => 1, 'max' => Tool::TRAY_SIZE_MAX]).
				$form->addon(s("largeur")).
				$form->number($field.'[width]', $default['width'] ?? Tool::TRAY_WIDTH_DEFAULT, ['min' => 1, 'max' => Tool::TRAY_SIZE_MAX]).
				$form->unit(s("cm"))
			).
			\util\FormUi::info(s("La surface occupée dans la pépinière est calculée avec cette taille."))
		);

		return $h;

	}

	public function getFieldFertilizer(\util\FormUi $form, string $field, ?array $default): string {

		$default ??= [];

		$h = '<div class="routine-fertilizer-wrapper routine-fertilizer-wrapper-field">';

			foreach([
				'n' => 'N',
				'p' => 'P',
				'k' => 'K',
				s("+"),
				'mgo' => 'MgO',
        ] as $key => $value) {

				if(is_int($key)) {

					$h .= $value;

				} else {

					$h .= '<div class="routine-fertilizer-element">';
						$h .= '<h5>'.$value.'</h5>';
						$h .= '<div class="routine-fertilizer-value">';
							$h .= $form->number($field.'['.$key.']', $default[$key] ?? '', ['min' => 0.0, 'step' => 0.1]);
						$h .= '</div>';
					$h .= '</div>';

				}

			}

		$h .= '</div>';

		return $h;

	}

	public static function getTdFertilizer(Tool $eTool): string {
		return '<td class="util-table-stack-block" data-label="'.s("Composition").'">'.self::getFertilizerComposition($eTool).'</td>';
	}

	public static function getFertilizerComposition(Tool $eTool): string {

		$h = '<div class="routine-fertilizer-wrapper routine-fertilizer-wrapper-field">';

			foreach([
				'n' => 'N',
				'p' => 'P',
				'k' => 'K',
				s("+"),
				'mgo' => 'MgO',
			] as $key => $value) {

				if(is_int($key)) {

					$h .= $value;

				} else {

					$h .= '<div class="routine-fertilizer-element">';
						$h .= '<h5>'.$value.'</h5>';
						$h .= '<div class="routine-fertilizer-value">';
							$h .= $eTool['routineValue'][$key] ?? \util\TextUi::none();
						$h .= '</div>';
					$h .= '</div>';

				}

			}

		$h .= '</div>';

		return $h;

	}

	public static function getThFertilizer(): string {

		$h = '<th>'.s("Composition").'</th>';

		return $h;

	}
	
	
	public function getSeparateFertilizer(array $elements, string $separator = '&nbsp;'): array {

		$major = [];
		$minor = [];

		if(array_filter($elements)) {

			foreach(['n' => 'N', 'p' => 'P', 'k' => 'K'] as $key => $label) {

				if($elements[$key]) {
					$major[] = $elements[$key].$separator.$label;
				}

			}

			foreach(['mgo' => 'MgO'] as $key => $label) {

				if($elements[$key]) {
					$minor[] = $elements[$key].$separator.$label;
				}

			}

		}

		return [$major, $minor];

	}

	public static function getListFertilizer(): array {

		return [
			'n' => 'N',
			'p' => 'P',
			'k' => 'K',
			'mgo' => 'MgO',
		];

	}

}
?>
