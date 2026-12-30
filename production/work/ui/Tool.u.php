<?php
namespace work;

class ToolUi {

	public function __construct() {

		\Asset::css('structure', 'tool.css');

	}

	public static function link(Tool $eTool, bool $newTab = FALSE): string {

		$eTool->expects(['id', 'name']);

		return '<a href="'.self::url($eTool).'" '.($newTab ? 'target="_blank"' : '').'>'.encode($eTool['name']).'</a>';

	}

	public static function url(Tool $eTool): string {

		$eTool->expects(['id']);

		return \structure\StructureUi::url(\structure\Structure::getConnected()).'/outil/'.$eTool['id'];

	}

	/**
	 * Les produits phytosanitaires sont un onglet du registre phytosanitaire, dont ils prennent l'adresse.
	 */
	public static function urlManage(\structure\Structure $eStructure, ?string $routineName = NULL): string {

		if($routineName === 'phyto') {
			return \toolbox\TreatmentUi::url($eStructure).'/produits';
		}

		return '/work/tool:manage?structure='.$eStructure['id'].''.($routineName ? '&routineName='.$routineName : '');

	}

	public function query(\PropertyDescriber $d, bool $multiple = FALSE) {

		$d->prepend = \Asset::icon('tools');
		$d->field = 'autocomplete';

		$d->placeholder ??= s("Ajoutez du matériel");
		$d->multiple = $multiple;
		$d->wrapper = 'tool';

		$d->autocompleteUrl = '/work/tool:query';
		$d->autocompleteResults = function(Tool|\Collection $e) {
			return self::getAutocomplete($e);
		};

		$d->attributes = [
			'data-autocomplete-id' => 'tool'
		];

	}

	/**
	 * Le matériel d'une intervention, chacun précédé du champ de son nombre. Le refus d'un nombre (`toolsQuantity`) s'écrit
	 * sur ce champ-ci, avec celui du matériel.
	 */
	public function queryUses(\PropertyDescriber $d): void {

		\Asset::js('work', 'tool.js');

		$this->query($d, TRUE);

		$d->wrapper = 'tools toolsQuantity';

		$d->autocompleteDefault = function(\series\Task|\sequence\Flow $e): \Collection {

			$e->expects(['cTool?', 'toolsUses', 'toolsDepartures']);

			$cTool = new \Collection();

			// Des copies : ce matériel vient d'un cache commun à tous les écrans de la structure (`ToolLib::deferred()`)
			foreach($e['cTool?']() as $eTool) {

				['quantity' => $quantity, 'removed' => $removed] = $e['toolsUses'][$eTool['id']];

				// Ce que l'intervention retire se coche plus bas (`getRemovableField()`)
				if($removed) {
					continue;
				}

				$eToolUsed = clone $eTool;
				$eToolUsed['quantity'] = $quantity;
				$eToolUsed['departures'] = $e['toolsDepartures'][$eTool['id']] ?? [];
				$cTool[] = $eToolUsed;

			}

			return $cTool;

		};

		$d->autocompleteResults = fn(Tool $eTool) => self::getUseAutocomplete($eTool, $eTool['quantity'], departures: $eTool['departures']);

	}

	/**
	 * « Matériel à retirer » d'une intervention, coché parmi ce qui est en place (`getRemovableField()`).
	 */
	public function queryRemovable(\PropertyDescriber $d): void {

		$d->wrapper = 'toolsRemoved';
		$d->label = fn(\series\Task|\sequence\Flow $e) => ToolUi::getTakenLabel($e);
		$d->field = fn(\util\FormUi $form, \series\Task|\sequence\Flow $e) => ToolUi::getRemovableField($form, $e);

	}

	public function queryProduct(\PropertyDescriber $d) {

		\Asset::js('work', 'routine.js');

		$d->prepend = \Asset::icon('search');
		$d->field = 'autocomplete';

		$d->autocompleteUrl = '/work/tool:queryProduct';
		$d->autocompleteResults = function(Tool $e) {
			return self::getProductAutocomplete($e);
		};

		$d->attributes = [
			'data-autocomplete-id' => 'product'
		];

	}

	public static function getAutocompleteTitle(string $title): array {

		return [
			'type' => 'title',
			'itemHtml' => '<div>'.encode($title).'</div>',
			'itemText' => $title,
		];

	}

	public static function getAutocompleteOthers(int $others): array {

		$text = p("+ {value} autre", "+ {value} autres", $others);

		return [
			'type' => 'disabled',
			'itemHtml' => '<div>'.$text.'</div>',
			'itemText' => $text,
		];

	}

	public static function getProductAutocomplete(Tool $eTool, ?string $withdrawn = NULL): array {

		if($eTool['routineName'] !== 'phyto') {
			return self::getAutocomplete($eTool);
		}

		$value = $eTool['routineValue'];

		$item = '<div>';
			$item .= '<div>'.encode($eTool['name']).'</div>';
			$item .= '<div class="util-annotation">'.implode(' · ', RoutineUi::getPhytoFacts($value['amm'], $value['functions'], $value['formulation'], $value['organic'])).'</div>';
			if($withdrawn !== NULL) {
				$item .= '<div class="util-annotation color-warning">'.$withdrawn.'</div>';
			}
		$item .= '</div>';

		return [
			'value' => $eTool['id'],
			'itemHtml' => $item,
			'itemText' => $eTool['name'],
			'treatment' => [
				'dose' => $value['dose'],
				'unit' => $value['unit'],
				'water' => $value['water'],
				'readyToUse' => $value['readyToUse']
			]
		];

	}

	public static function getProductCreateAutocomplete(string $query): array {

		return [
			'class' => 'autocomplete-link',
			'value' => 'new',
			'itemHtml' => \Asset::icon('plus-circle').'<div>'.s("Créer « {value} »", encode($query)).'</div>',
			'itemText' => $query
		];

	}

	public static function getCatalogAutocomplete(\reference\Phyto $ePhyto): array {

		return [
			'value' => 'amm-'.$ePhyto['amm'],
			'treatment' => $ePhyto['treatment']
		] + RoutineUi::getPhytoAutocomplete($ePhyto);

	}

	public static function getAutocomplete(Tool $eTool, string $more = ''): array {

		\Asset::css('media', 'media.css');

		$item = self::getVignette($eTool, '3.5rem', '2.5rem');
		$item .= '<div>'.encode($eTool['name']).$more.'</div>';

		return [
			'value' => $eTool['id'],
			'itemHtml' => $item,
			'itemText' => $eTool['name']
		];

	}

	/**
	 * Un plateau n'a pas de nombre ici, la pépinière le compte depuis les plants (`Tool::isRemovable()`).
	 *
	 * @param bool $proposed Le matériel n'est encore que proposé : son champ reste désactivé jusqu'au choix (`tool.js`), car
	 * la liste des résultats vit dans le formulaire et l'enverrait.
	 * @param array $departures Ce qui le retire plus tard (`ToolLib::fillRemovals()`), à la semaine enregistrée : `tool.js`
	 * l'ôte quand la semaine change.
	 */
	public static function getUseAutocomplete(Tool $eTool, mixed $quantity = NULL, bool $proposed = FALSE, array $departures = []): array {

		$autocomplete = self::getAutocomplete($eTool, ($departures === []) ? '' : '<div class="util-annotation" data-work-tool-departures>'.self::getDepartures($departures).'</div>');

		$item = '<div class="tool-use">';

			if($eTool->isRemovable()) {

				// Les bornes d'un nombre sont celles du stock (`ToolLib::isQuantities()`)
				$item .= '<div class="tool-use-quantity">';
					$item .= new \util\FormUi()->dynamicField(new Tool(['stock' => self::getQuantity($quantity)]), 'stock', function(\PropertyDescriber $d) use($eTool, $proposed) {

						$d->name = 'toolsQuantity['.$eTool['id'].']';
						$d->placeholder = s("Nombre");
						$d->unit = NULL;
						$d->attributes['class'] = 'form-number-fill';

						if($proposed) {
							$d->attributes['disabled'] = 'disabled';
						}

					});
					$item .= '<span>×</span>';
				$item .= '</div>';

			}

			$item .= $autocomplete['itemHtml'];

		$item .= '</div>';

		return ['itemHtml' => $item] + $autocomplete;

	}

	/**
	 * La ligne qui finit une recherche de matériel sans rien de tapé, comme celle des espèces (\plant\PlantUi::getAutocompleteCreate()).
	 * Une recherche bornée à une intervention (`$eAction`, l'étape d'une série) la passe à la création, qui y lie le matériel.
	 */
	public static function getAutocompleteCreate(\structure\Structure $eStructure, string $autocomplete, Action $eAction): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.s("Ajouter un nouveau matériel").'</div>';

		$link = '/work/tool:create?structure='.$eStructure['id'].'&autocomplete='.urlencode($autocomplete);

		if($eAction->notEmpty()) {
			$link .= '&action='.$eAction['id'];
		}

		return [
			'type' => 'link',
			'link' => $link,
			'itemHtml' => $item
		];

	}

	public static function getVignette(Tool $eTool, string $width, string $height): string {

		$eTool->expects(['id', 'vignette', 'routineName']);

		$ui = new \media\ToolVignetteUi();

		// min(…, 100%) ne se résout pas dans une piste auto ou une boîte flexible : la vignette y compte pour la largeur de son icône, puis s'écrase.
		$style = str_ends_with($width, '%') ? '' : 'width: '.$width.'; max-width: 100%; ';
		$style .= 'border-radius: var(--radius); ';

		if($eTool['vignette'] === NULL) {
			$style .= 'background-color: var(--background-light); color: var(--muted); font-size: '.new \media\ToolVignetteUi()->getFactorSize(str_ends_with($width, '%') ? $height : $width, 0.45);
			$content = \Asset::icon($eTool['routineName'] === 'phyto' ? 'capsule' : 'tools');
		} else {

			$format = $ui->convertToFormat(str_ends_with($width, '%') ? $height : $width);
			$style .= 'background-color: white; background-image: url('.$ui->getUrlByElement($eTool, $format).');';
			$content = '';

		}

		return '<div class="media-rectangle-view" style="'.$ui->getRectangleCss($width, $height).'; '.$style.'">'.$content.'</div>';

	}

	/**
	 * Le nombre d'un matériel, tel qu'il s'écrit dans un texte ou dans un champ. Tout écran le lit par ici : la colonne est
	 * un json que l'import d'une copie de structure recopie sans le juger, et seule la conversion en exclut du balisage.
	 */
	public static function getQuantity(mixed $quantity): ?int {
		return ($quantity === NULL) ? NULL : (int)$quantity;
	}

	/**
	 * « 40 × Arceau », ou le nom seul quand le nombre n'est pas saisi.
	 */
	public static function getQuantityName(Tool $eTool, mixed $quantity): string {

		$name = encode($eTool['name']);

		if($quantity === NULL) {
			return $name;
		}

		return s("{quantity}&nbsp;×&nbsp;{name}", [
			'quantity' => '<b class="color-text">'.\util\TextUi::number(self::getQuantity($quantity)).'</b>',
			'name' => $name
		]);

	}

	/**
	 * @param array $uses Le nombre de chaque matériel (`ToolLib::getUses()`), où un produit ne figure pas.
	 * @param array $departures Ce qui retire plus tard chaque matériel (`ToolLib::fillRemovals()`), seulement pour qui l'est.
	 */
	public function getList(\Collection $cTool, array $uses = [], array $departures = []): string {

		$h = '<div class="tool-list">';
			foreach($cTool as $eTool) {
				$departure = self::getDepartures($departures[$eTool['id']] ?? []);
				$h .= $this->getListItem($eTool, self::getQuantityName($eTool, $uses[$eTool['id']]['quantity'] ?? NULL).(($departure === '') ? '' : self::getNote($departure)));
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le matériel que retire une intervention, avec ce qui en reste en place quand elle n'en retire qu'une partie.
	 *
	 * @param \Collection $cTool Le matériel qu'elle retire (`getTaken()`).
	 * @param array $taken Ce qu'elle en retire (`ToolLib::fillRemovals()`).
	 * @param string $title « À retirer » (`getTakenTitle()`), vide quand un libellé le dit déjà.
	 */
	public function getTakenList(\Collection $cTool, array $taken, string $title = ''): string {

		$h = '<div class="tool-list tool-list-taken">';

			if($title !== '') {
				$h .= '<span class="util-annotation tool-list-title">'.$title.'</span>';
			}

			foreach($cTool as $eTool) {
				$h .= $this->getListItem($eTool, self::getTakenName($eTool, $taken[$eTool['id']]));
			}

		$h .= '</div>';

		return $h;

	}

	/** « 25 × Arceau 15 restent » : un matériel retiré, et ce qui en reste après un retrait partiel (`toolsTaken`). */
	public static function getTakenName(Tool $eTool, array $use): string {
		return self::getQuantityName($eTool, $use['quantity']).self::getLeft($use['left']);
	}

	private function getListItem(Tool $eTool, string $name): string {

		$h = '<a href="'.self::url($eTool).'" class="tool-list-item">';
			$h .= self::getVignette($eTool, '2.7rem', '1.8rem');
			$h .= '<span>'.$name.'</span>';
		$h .= '</a>';

		return $h;

	}

	/** Le matériel de `$cTool` que retire l'intervention (`toolsTaken`, `ToolLib::fillRemovals()`). */
	public static function getTaken(\Collection $cTool, array $taken): \Collection {
		return $cTool->find(fn(Tool $eTool) => array_key_exists($eTool['id'], $taken));
	}

	/** Le matériel de `$cTool` que l'intervention pose. */
	public static function getLaid(\Collection $cTool, array $taken): \Collection {
		return $cTool->find(fn(Tool $eTool) => array_key_exists($eTool['id'], $taken) === FALSE);
	}

	/** Ce qui ouvre la ligne du matériel qu'une intervention retire. Une étape d'itinéraire n'est jamais faite. */
	public static function getTakenTitle(\series\Task|\sequence\Flow $e): string {
		return self::isDone($e) ? s("Retiré") : s("À retirer");
	}

	public static function getTakenLabel(\series\Task|\sequence\Flow $e): string {
		return self::isDone($e) ? s("Matériel retiré") : s("Matériel à retirer");
	}

	private static function isDone(\series\Task|\sequence\Flow $e): bool {
		return ($e instanceof \series\Task and $e->isDone());
	}

	private static function getNote(string $text): string {
		return ' <span class="util-annotation util-unit-breakable">'.$text.'</span>';
	}

	/**
	 * « 15 restent », après un retrait partiel. Rien quand tout est parti, ou quand le nombre en place ne se connait pas.
	 */
	public static function getLeft(?int $left): string {

		if($left === NULL or $left === 0) {
			return '';
		}

		return self::getNote(p("{value} reste", "{value} restent", $left, ['value' => \util\TextUi::number($left)]));

	}

	/**
	 * « retrait en s19 », « retrait de 25 en s19, de 15 en s22 », ou « retrait partiel en s19 » quand une autre pose le
	 * partage et que son nombre ne se dit plus pour celle-ci.
	 *
	 * @param array $departures Les retraits d'un seul matériel (`ToolLib::fillRemovals()`).
	 */
	public static function getDepartures(array $departures): string {

		$departuresByWeek = [];

		foreach($departures as $departure) {

			// Deux interventions de la même semaine s'annoncent ensemble
			if($departuresByWeek !== [] and array_last($departuresByWeek)['rank'] === $departure['rank']) {

				$before = array_pop($departuresByWeek);

				$departure['quantity'] = ($before['quantity'] === NULL or $departure['quantity'] === NULL) ? NULL : $before['quantity'] + $departure['quantity'];
				$departure['shared'] = ($before['shared'] or $departure['shared']);

			}

			$departuresByWeek[] = $departure;

		}

		$texts = [];

		foreach($departuresByWeek as $departure) {

			['quantity' => $quantity, 'left' => $left, 'shared' => $shared] = $departure;

			$values = [
				'week' => self::getDepartureWeek($departure),
				'quantity' => \util\TextUi::number(self::getQuantity($quantity)) ?? ''
			];

			$isFirst = ($texts === []);

			if($shared and $left !== 0) {
				$texts[] = $isFirst ? s("retrait partiel en&nbsp;{week}", $values) : s("partiel en&nbsp;{week}", $values);
			} else if($shared === FALSE and $quantity !== NULL and ($left !== 0 or count($departuresByWeek) > 1)) {
				$texts[] = $isFirst ? s("retrait de&nbsp;{quantity} en&nbsp;{week}", $values) : s("de&nbsp;{quantity} en&nbsp;{week}", $values);
			} else {
				$texts[] = $isFirst ? s("retrait en&nbsp;{week}", $values) : s("en&nbsp;{week}", $values);
			}

		}

		return implode(', ', $texts);

	}

	/** « s19 », et l'année ou la saison quand ce n'est pas celle de l'intervention d'où l'on parle : « s2, 2027 », « s20, saison 2 ». */
	private static function getDepartureWeek(array $departure): string {

		['e' => $e, 'week' => $week, 'year' => $year, 'season' => $season] = $departure;

		if($season !== NULL) {
			return s("s{week}, saison {season}", ['week' => $week, 'season' => $season]);
		}

		if($year === NULL) {
			return s("s{value}", $week);
		}

		if($e instanceof \sequence\Flow) {
			$year = match($year) {
				-1 => s("n-1"),
				0 => s("n"),
				1 => s("n+1")
			};
		}

		return s("s{week}, {year}", ['week' => $week, 'year' => $year]);

	}

	/**
	 * Le départ de tout le matériel que pose l'intervention, quand c'est le même : il se dit une fois, à côté de son nom.
	 * Vide sinon, et chaque matériel dit le sien (`getList()`).
	 */
	public static function getDepartureNote(\series\Task|\sequence\Flow $e): string {

		$e->expects(['cTool?', 'toolsTaken', 'toolsDepartures']);

		$texts = [];

		foreach(self::getLaid($e['cTool?'](), $e['toolsTaken']) as $eTool) {
			$texts[] = self::getDepartures($e['toolsDepartures'][$eTool['id']] ?? []);
		}

		return (count(array_unique($texts)) === 1 and $texts[0] !== '') ? self::getNote($texts[0]) : '';

	}

	/**
	 * La place du matériel à retirer dans un formulaire, vide tant que rien n'est en place. L'écran y redemande
	 * `getRemovableGroup()` quand la série ou la semaine change (`WorkToolRemoval`, `tool.js`).
	 */
	public static function getRemovableWrapper(\util\FormUi $form, \series\Task|\sequence\Flow $e): string {

		\Asset::js('work', 'tool.js');

		return '<div data-ref="toolsRemoved">'.self::getRemovableGroup($form, $e).'</div>';

	}

	/**
	 * Le matériel à retirer (`ToolLib::fillRemovable()`), replié derrière un lien tant que rien ne l'attend :
	 * `WorkToolRemoval` montre l'un ou l'autre.
	 */
	public static function getRemovableGroup(\util\FormUi $form, \series\Task|\sequence\Flow $e): string {

		$e->expects(['cToolRemovable']);

		if($e['cToolRemovable']->empty()) {
			return '';
		}

		$h = '<div data-work-tool-removal onrender="WorkToolRemoval.start(this)">';
			$h .= $form->group(content: '<a class="btn btn-xs btn-outline-primary" data-work-tool-removal-open>'.s("Retirer du matériel en place").'</a>', attributes: ['data-work-tool-removal-link' => 'true']);
			$h .= $form->dynamicGroup($e, 'toolsRemoved');
		$h .= '</div>';

		return $h;

	}

	/**
	 * Une ligne par matériel, cochée quand l'intervention le retire. Le nombre affiché est celui qui part vraiment, et le
	 * champ caché celui qui est posté : l'enregistré, vide pour tout retirer, jusqu'à ce qu'on en saisisse un autre.
	 */
	public static function getRemovableField(\util\FormUi $form, \series\Task|\sequence\Flow $e): string {

		$e->expects(['action', 'cToolRemovable']);

		$h = '<div class="autocomplete-items autocomplete-items-multiple tool-removable">';

			foreach($e['cToolRemovable'] as $eTool) {

				$tool = $eTool['id'];
				$inPlace = self::getQuantity($eTool['inPlace']);
				$quantity = self::getQuantity($eTool['quantity']);
				$disabled = $eTool['removed'] ? [] : ['disabled' => 'disabled'];

				$h .= '<label class="autocomplete-item tool-use" data-work-tool-removable="'.$tool.'" data-in-place="'.$inPlace.'" data-repeated="'.self::getQuantity($eTool['repeated']).'"'.($eTool['action']->is($e['action']) ? ' data-expected' : '').'>';

					$h .= $form->inputCheckbox('toolsRemoved[]', $tool, ['checked' => $eTool['removed']]);

					$h .= '<div class="tool-use-quantity">';
						$h .= $form->number(NULL, ($inPlace === NULL) ? $quantity : min($quantity ?? $inPlace, $inPlace), [
							'min' => 1,
							'max' => $inPlace ?? Tool::model()->getPropertyRange('stock')[1],
							'placeholder' => $inPlace ?? s("Nombre"),
							'class' => 'form-number-fill'
						] + $disabled);
						$h .= $form->hidden('toolsQuantity['.$tool.']', $quantity, $disabled);
						$h .= '<span>×</span>';
					$h .= '</div>';

					$notes = '';

					if($inPlace !== NULL) {
						$notes .= '<div class="util-annotation hide" data-work-tool-left '.attr('data-text', json_encode([
							p("{left} sur {total} reste en place", "{left} sur {total} restent en place", 1, ['left' => '{left}', 'total' => $inPlace]),
							p("{left} sur {total} reste en place", "{left} sur {total} restent en place", 2, ['left' => '{left}', 'total' => $inPlace])
						])).'></div>';
					}

					if($eTool['departure'] !== []) {
						$week = self::getDepartureWeek($eTool['departure']);
						$notes .= '<div class="util-annotation">'.($eTool['departure']['done'] ? s("retiré en&nbsp;{value}", $week) : s("retrait prévu en&nbsp;{value}", $week)).'</div>';
					}

					$h .= self::getAutocomplete($eTool, $notes)['itemHtml'];

				$h .= '</label>';

			}

		$h .= '</div>';

		return $h;

	}

	public function display(\structure\Structure $eStructure, Tool $eTool): \Panel {

		\Asset::css('work', 'routine.css');

		$presentation = '<dl class="util-presentation util-presentation-1">';

			if($eTool['action']->notEmpty()) {
				$presentation .= '<dt>'.s("Intervention").'</dt>';
				$presentation .= '<dd>'.encode($eTool['action']['name']).'</dd>';
			}

			if($eTool['routineName'] === 'phyto') {
				$presentation .= $this->getPhytoPresentation($eTool);
			}

			if(
				$eTool['stock'] and
				$eTool['followed'] === FALSE
			) {
				$presentation .= '<dt>'.s("En stock").'</dt>';
				$presentation .= '<dd>'.$eTool['stock'].'</dd>';
			}

			if($eTool['comment'] !== NULL) {
				$presentation .= '<dt>'.s("Observations").'</dt>';
				$presentation .= '<dd>'.encode($eTool['comment']).'</dd>';
			}

		$presentation .= '</dl>';

		$h = \main\DesignUi::getVignette('div', self::getVignette($eTool, width: '8rem', height: '6rem'), $presentation);

		if($eTool['routineName'] === 'phyto' and $eTool['cPhytoUsage']->notEmpty()) {
			$h .= '<h3 class="mt-2">'.s("Doses autorisées").'</h3>';
			$h .= new RoutineUi()->getPhytoUsages($eTool['cPhytoUsage']);
		}

		if($eTool['routineName'] === 'fertilizer' and array_filter($eTool['routineValue'])) {
			$h .= '<h3 class="mt-2">'.s("Composition").'</h3>';
			$h .= RoutineUi::getFertilizerComposition($eTool);
		}

		return new \Panel(
			id: 'panel-tool-display',
			title: encode($eTool['name']),
			body: $h
		);

	}

	protected function getPhytoPresentation(Tool $eTool): string {

		$value = $eTool['routineValue'];

		$h = '';

		if($value['amm'] !== NULL) {

			$withdrawn = RoutineUi::getPhytoWithdrawn($value['amm'], $eTool['ePhyto']);

			$h .= '<dt>'.s("AMM").'</dt>';
			$h .= '<dd>';
				$h .= encode($value['amm']);
				if($withdrawn !== NULL) {
					$h .= '<div class="util-annotation color-warning">'.$withdrawn.'</div>';
				}
			$h .= '</dd>';

		}

		if($value['functions'] !== NULL) {
			$h .= '<dt>'.s("Fonction").'</dt>';
			$h .= '<dd>'.encode($value['functions']).'</dd>';
		}

		if($value['formulation'] !== NULL) {
			$h .= '<dt>'.s("Formulation").'</dt>';
			$h .= '<dd>'.encode($value['formulation']).'</dd>';
		}

		if($value['organic']) {
			$h .= '<dt>'.s("Agriculture biologique").'</dt>';
			$h .= '<dd>'.\structure\StructureUi::getOrganicLogo(\structure\Structure::YES, '1.5rem').'</dd>';
		}

		$h .= '<dt>'.s("Dose par défaut").'</dt>';
		$h .= '<dd>'.RoutineUi::getPhytoDose($value['dose'], $value['unit']).'</dd>';

		if($value['water'] !== NULL) {
			$h .= '<dt>'.s("Bouillie").'</dt>';
			$h .= '<dd>'.s("{value} L/ha", \util\TextUi::number($value['water'], NULL)).'</dd>';
		} else if($value['readyToUse']) {
			$h .= '<dt>'.s("Bouillie").'</dt>';
			$h .= '<dd><span class="color-muted">'.s("Prêt à l'emploi").'</span></dd>';
		}

		return $h;

	}

	public function getManageTitle(\structure\Structure $eStructure, ?string $routineName, array $tools, \Collection $cTool, \Search $search): string {

		// Les produits de traitement sont un onglet du registre (`toolbox\TreatmentUi::getTabs()`), qui en porte le titre et
		// tient lieu de retour.
		if($routineName === 'phyto') {
			$title = s("Registre phytosanitaire");
			$back = '';
		} else {
			$title = $routineName ? RoutineUi::getProperty($routineName, 'title') : s("Matériel");
			$back = \structure\StructureUi::urlSettingsProduction($eStructure);
		}

		if($this->isEmpty($tools, $cTool, $search)) {
			return \main\DesignUi::getPageHeader($title, back: $back);
		}

		$searchTool = '';

		if($routineName === NULL) {
			$searchTool = '<a '.attr('onclick', 'Lime.Search.toggle("#tool-search")').' class="btn btn-only-icon btn-outline-secondary">'.\Asset::icon('search').'</a>';
		}

		// Le bouton des produits de traitement est dans le titre de leur liste (getManage()), sous les onglets du registre.
		return \main\DesignUi::getPageHeader(
			$title,
			back: $back,
			tools: $searchTool,
			create: ($routineName === 'phyto') ? '' : \main\DesignUi::getCreateButton('/work/tool:create?structure='.$eStructure['id'].($routineName ? '&routineName='.$routineName : ''), $routineName ? RoutineUi::getProperty($routineName, 'createButton') : s("Nouveau matériel"))
		);

	}

	public function getManage(\structure\Structure $eStructure, ?string $routineName, array $tools, \Collection $cTool, Tool $eToolNew, \Collection $cActionUsed, \Search $search): string {

		// Sans produit de traitement, la section garde son titre et le bloc vide ne porte que l'état et le geste d'ajout,
		// qui ouvre le panneau de création comme « Nouveau produit » (demandes du 19/12/2026 et du 20/12/2026).
		if($routineName === 'phyto' and $this->isEmpty($tools, $cTool, $search)) {

			$h = \main\DesignUi::getTitle('h2', s("Mes produits phytosanitaires"));
			$h .= \main\DesignUi::getBlockEmpty(
				'',
				RoutineUi::getProperty('phyto', 'nothing'),
				'<a href="/work/tool:create?structure='.$eStructure['id'].'&routineName=phyto" class="btn btn-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter un produit").'</a>'
			);

		} else if($this->isEmpty($tools, $cTool, $search)) {

			$h = '<div class="util-block-info">';
				$h .= ($routineName ? RoutineUi::getProperty($routineName, 'nothing') : s("Vous n'avez pas encore ajouté de matériel. Le matériel sert à suivre les stocks et à indiquer quoi utiliser pour chaque intervention."));
			$h .= '</div>';

			$h .= '<h4>'.($routineName ? RoutineUi::getProperty($routineName, 'createTitle') : s("Ajouter un matériel")).'</h4>';

			$h .= $this->createForm($eToolNew, 'inline');

		} else {

			$h = '';

			if($routineName === 'phyto') {
				$create = '<a href="/work/tool:create?structure='.$eStructure['id'].'&routineName=phyto" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.RoutineUi::getProperty('phyto', 'createButton').'</a>';
				$h .= \main\DesignUi::getTitle('h2', s("Mes produits phytosanitaires"), $create, nowrap: TRUE);
			}

			if($tools[Tool::INACTIVE] > 0) {

				$url = self::urlManage($eStructure, $routineName);
				$separator = str_contains($url, '?') ? '&' : '?';
				$query = $search->toQuery(['status']);

				$tabs = '<a href="'.$url.($query === '' ? '' : $separator.$query).'" class="tab-item '.($search->get('status') === Tool::ACTIVE ? 'selected' : '').'"><span>'.($routineName ? RoutineUi::getProperty($routineName, 'tabActive') : s("Matériel activé")).' '.\main\DesignUi::getCounter($tools[Tool::ACTIVE], 'solid').'</span></a>';
				$tabs .= '<a href="'.$url.$separator.($query === '' ? '' : $query.'&').'status='.Tool::INACTIVE.'" class="tab-item '.($search->get('status') === Tool::INACTIVE ? 'selected' : '').'"><span>'.($routineName ? RoutineUi::getProperty($routineName, 'tabInactive') : s("Matériel désactivé")).' '.\main\DesignUi::getCounter($tools[Tool::INACTIVE], 'solid').'</span></a>';

				$h .= \main\DesignUi::getPageTabs($tabs);

			}

			if($routineName === NULL) {
				$h .= $this->getSearch($eStructure, $cActionUsed, $search);
			}

			if($cTool->empty()) {

				if($routineName !== NULL) {
					$empty = RoutineUi::getProperty($routineName, 'empty');
				} else if($search->empty(['status']) === FALSE) {
					$empty = s("Aucun matériel ne correspond à votre recherche.");
				} else if($search->get('status') === Tool::ACTIVE) {
					$empty = s("Vous n'utilisez plus aucun matériel.");
				} else {
					$empty = s("Aucun matériel n'est désactivé.");
				}

				$h .= \main\DesignUi::getCallout('info', $empty);

			} else {

				if($routineName !== NULL and array_key_exists('list', RoutineUi::get($routineName))) {
					return $h.RoutineUi::getProperty($routineName, 'list')($cTool);
				}

				\Asset::css('work', 'routine.css');

				// Au téléphone, chaque matériel est une carte : la vignette et le nom en tête, puis l'intervention et le stock à parts égales
				// sous leurs libellés, la roue en geste de la carte. La composition d'un intrant, plus large qu'une demi-carte, prend sa
				// rangée et laisse le stock à la suivante : util-table-stack-equal ne s'y pose pas.
				$h .= '<table class="tool-manage util-table-stack util-list-cards'.($routineName === NULL ? ' util-table-stack-equal' : '').'">';
					$h .= '<thead>';
						$h .= '<tr>';
							$h .= '<th></th>';
							$h .= '<th>'.s("Nom").'</th>';

							if($routineName) {
								$h .= RoutineUi::getProperty($routineName, 'th')();
							} else {
								$h .= '<th>'.s("Intervention").'</th>';
							}

							$h .= '<th class="text-end">'.s("En stock").'</th>';
							$h .= '<th></th>';
						$h .= '</tr>';
					$h .= '</thead>';

					$h .= '<tbody>';

					Tool::setQuickAttribute('structure', \structure\Structure::getConnected()['id']);

					foreach($cTool as $eTool) {

						$h .= '<tr class="util-table-stack-lead">';
							$h .= '<td class="td-min-content">';
								$h .= new \media\ToolVignetteUi()->getCamera($eTool, width: '4.8rem', height: '3.6rem');
							$h .= '</td>';
							$h .= '<td class="util-list-subject">';
								$h .= ToolUi::link($eTool);
								if($eTool['routineName'] !== NULL) {
									$summary = RoutineUi::getProperty($eTool['routineName'], 'summary')($eTool);
									if($summary) {
										$h .= '<div class="color-muted">';
											$h .= $summary;
										$h .= '</div>';
									}
								}
							$h .= '</td>';

							if($routineName) {
								$h .= RoutineUi::getProperty($routineName, 'td')($eTool);
							} else {

								$h .= '<td data-label="'.s("Intervention").'">';
									if($eTool['action']->empty()) {
									   $action = '<i>'.s("Matériel polyvalent").'</i>';
									} else {
										$action = encode($eTool['action']['name']);
									}
									$h .= $eTool->quick('action', $action);
								$h .= '</td>';

							}
							$h .= '<td class="text-end" data-label="'.s("En stock").'">';
								if($eTool['followed']) {
									$h .= \util\TextUi::none();
								} else {
									$h .= $eTool->quick('stock', $eTool['stock'] ?? \util\TextUi::none());
								}
							$h .= '</td>';
							$h .= '<td class="text-end util-table-stack-action">';

								$h .= $this->getDropdown($eTool, $routineName);

							$h .= '</td>';
						$h .= '</tr>';
					}
					$h .= '</tbody>';
				$h .= '</table>';

			}

		}

		return $h;

	}

	/**
	 * La roue d'un matériel ou d'un produit. `$rowMenu` à TRUE la remplace au téléphone par le menu que son rang ouvre
	 * (`\main\DesignUi::getGear()`), dont la fiche de l'élément, que son nom ouvre au bureau, est alors la première entrée.
	 */
	public function getDropdown(Tool $eTool, ?string $routineName, bool $rowMenu = FALSE): string {

		$items = '';

		if($rowMenu) {
			$items .= '<a href="'.self::url($eTool).'" class="dropdown-item hide-md-up">'.s("Voir la fiche").'</a>'; // le CSS ne fait pas du nom du rang une entrée de sa roue
		}

		$items .= '<a href="/work/tool:update?structure='.\structure\Structure::getConnected()['id'].'&id='.$eTool['id'].'" class="dropdown-item">';
			$items .= ($routineName ? RoutineUi::getProperty($routineName, 'dropdownUpdate') : s("Modifier le matériel"));
		$items .= '</a> ';

		$items .= match($eTool['status']) {

			Tool::ACTIVE => '<a data-ajax="/work/tool:doUpdateStatus" post-structure="'.\structure\Structure::getConnected()['id'].'" post-id="'.$eTool['id'].'" post-status="'.Tool::INACTIVE.'" class="dropdown-item">'.($routineName ? RoutineUi::getProperty($routineName, 'dropdownDisable') : s("Désactiver le matériel")).'</a>',
			Tool::INACTIVE => '<a data-ajax="/work/tool:doUpdateStatus" post-structure="'.\structure\Structure::getConnected()['id'].'" post-id="'.$eTool['id'].'" post-status="'.Tool::ACTIVE.'" class="dropdown-item">'.($routineName ? RoutineUi::getProperty($routineName, 'dropdownEnable') : s("Réactiver le matériel")).'</a>'

		};

		$items .= '<div class="dropdown-divider"></div>';

		$items .= '<a data-ajax="/work/tool:doDelete" data-confirm="'.($routineName ? RoutineUi::getProperty($routineName, 'deleteConfirm') : s("Supprimer ce matériel ?")).'" post-structure="'.\structure\Structure::getConnected()['id'].'" post-id="'.$eTool['id'].'" class="dropdown-item">';
			$items .= ($routineName ? RoutineUi::getProperty($routineName, 'dropdownDelete') : s("Supprimer le matériel"));
		$items .= '</a>';

		return \main\DesignUi::getGear($items, encode($eTool['name']), rowMenu: $rowMenu);

	}

	protected function isEmpty(array $tools, \Collection $cTool, \Search $search): string {

		return (
			$cTool->empty() and
			$search->empty(['status']) and
			$tools[Tool::INACTIVE] === 0
		);

	}

	public function getSearch(\structure\Structure $eStructure, \Collection $cActionUsed, \Search $search): string {

		$h = '<div id="tool-search" class="util-block-search '.($search->empty(['status']) ? 'hide' : '').'">';

			$form = new \util\FormUi();

			$h .= $form->openAjax('/work/tool:manage', ['method' => 'get', 'class' => 'util-search']);
				$h .= $form->hidden('structure', $eStructure['id']);

				$h .= $form->searchField($form->text('name', $search->get('name'), ['placeholder' => s("Nom du matériel")]), s("Nom"));
				$h .= $form->searchField($form->select('action', $cActionUsed, $search->get('action')), s("Intervention"));
				$h .= $form->searchSubmit(self::urlManage($eStructure), TRUE);

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ouverte depuis une recherche de matériel (`$autocomplete`, l'id de son champ), la création rend le matériel à ce
	 * champ : se refermer ne recharge pas le formulaire qui le cherchait, qui perdrait sa saisie. Un produit
	 * phytosanitaire ne recharge la page qu'à l'enregistrement (doCreate, tool.v.php) : fermé sans rien ajouter, le
	 * panneau laisse la page telle quelle. `$routines` donne les types de matériel de l'intervention liée d'avance.
	 */
	public function create(Tool $eTool, ?string $autocomplete = NULL, array $routines = []): \Panel {

		return new \Panel(
			id: 'panel-tool-create',
			title: $eTool->getStandaloneRoutine('createTitle') ?? s("Ajouter un nouveau matériel"),
			body: $this->createForm($eTool, 'panel', $autocomplete, $routines),
			close: ($autocomplete === NULL and $eTool['routineName'] !== 'phyto') ? 'reload' : 'passthrough'
		);

	}

	public function createForm(Tool $eTool, string $origin, ?string $autocomplete = NULL, array $routines = []): string {

		$eTool->expects([
			'structure',
			'routineName'
		]);

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/tool:doCreate', ['data-ajax-origin' => $origin]);

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eTool['structure']['id']);

			if($autocomplete !== NULL) {
				$h .= $form->hidden('autocomplete', $autocomplete);
			}

			if($eTool->getStandaloneRoutine('nameInField') !== TRUE) {
				$h .= $form->dynamicGroup($eTool, 'name*', function(\PropertyDescriber $d) use($eTool) {
					$d->label = $eTool->getStandaloneRoutine('nameField') ?? $d->label;
				});
			}

			if($eTool->isStandaloneRoutine()) {
				$h .= $form->hidden('action', $eTool['action']);
			} else {
				$h .= $form->dynamicGroup($eTool, 'action');
			}

			// Une intervention liée d'avance montre ses types de matériel (`$routines`), comme quand on la choisit (Routine.refresh())
			if($eTool['routineName'] === NULL) {
				$h .= new RoutineUi()->getRoutinesGroup($form, $eTool, $routines, withChoice: TRUE);
			} else {
				$h .= new RoutineUi()->getRoutinesGroup($form, $eTool, [$eTool['routineName']]);
			}
			$h .= $form->dynamicGroups($eTool, ['stock', 'comment']);

			$h .= $form->group(
				content: $form->submit(s("Ajouter"))
			);

		$h .= $form->close();

		return $h;

	}

	public function update(Tool $eTool, array $routines): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/work/tool:doUpdate');

			$h .= $form->hidden('structure', $eTool['structure']);
			$h .= $form->hidden('id', $eTool['id']);
			$h .= $form->hidden('origin', GET('origin'));

			if($eTool->getStandaloneRoutine('nameInField') !== TRUE) {
				$h .= $form->dynamicGroup($eTool, 'name', function(\PropertyDescriber $d) use($eTool) {
					$d->label = $eTool->getStandaloneRoutine('nameField') ?? $d->label;
				});
			}

			// La photo ne passe pas par ce formulaire : l'appareil photo poste pour son compte.
			$h .= $form->group(
				s("Photo"),
				new \media\ToolVignetteUi()->getCamera($eTool, width: '8rem', height: '6rem')
			);

			// Un matériel qui devient un produit construit encore son action (ToolLib::getPropertiesUpdate()).
			if($eTool->isStandaloneRoutine()) {
				$h .= $form->hidden('action', $eTool['action']);
			} else {
				$h .= $form->dynamicGroup($eTool, 'action');
			}

			if(
				$eTool['routineName'] === NULL and
				$eTool['productRoutine'] !== NULL
			) {
				$h .= $form->group(
					s("Type de matériel"),
					'<a href="/work/tool:update?structure='.\structure\Structure::getConnected()['id'].'&id='.$eTool['id'].'&routineName='.$eTool['productRoutine'].'" class="btn btn-outline-primary">'.RoutineUi::getProperty($eTool['productRoutine'], 'convertButton').'</a>'
				);
			}

			// Un matériel sans type garde le choix des types de son intervention, comme à la création, sauf quand le
			// groupe « Type de matériel » au-dessus propose déjà d'en faire un produit
			$h .= new RoutineUi()->getRoutinesGroup($form, $eTool, array_keys($routines), withChoice: $eTool['productRoutine'] === NULL);
			if($eTool['followed']) {
				// L'immatriculation suit le compteur coché (`ToolboxMaintenance.changeMeter()`).
				\Asset::css('toolbox', 'maintenance.css');
				\Asset::js('toolbox', 'maintenance.js');
				$h .= $form->dynamicGroup($eTool['eEquipment'], 'meter');
				$h .= $form->dynamicGroup($eTool['eEquipment'], 'registration');
			} else {
				$h .= $form->dynamicGroup($eTool, 'stock');
			}

			$h .= $form->dynamicGroup($eTool, 'comment');

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-tool-update',
			title: $eTool->getStandaloneRoutine('updateTitle') ?? s("Modifier le matériel"),
			body: $h,
			close: 'reload'
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Tool::model()->describer($property, [
			'name' => s("Nom du matériel"),
			'action' => s("Lier ce matériel à une intervention"),
			'stock' => s("Quantité en stock à la ferme"),
			'comment' => s("Observations"),
		]);

		switch($property) {

			case 'id' :
				$d->autocompleteBody = function(\util\FormUi $form, Tool $e) {
					$e->expects(['structure']);
					return [
						'structure' => $e['structure']->empty() ? NULL : $e['structure']['id']
					];
				};
				new ToolUi()->query($d);
				break;

			case 'action' :
				\Asset::js('work', 'routine.js');
				$d->placeholder = s("Non, matériel polyvalent");
				$d->values = fn(Tool $e) => $e['cAction'] ?? $e->expects(['cAction']);
				$d->attributes = [
					'onchange' => 'Routine.refresh(this)'
				];
				// L'intervention se change depuis la liste du matériel : la tête dit lequel
				$d->quickTitle = fn(Tool $e) => $e['name'];
				break;

			case 'stock' :
				$d->quickTitle = s("En stock");
				$d->quickTitleIsLabel = TRUE;
				$d->unit = s("unité(s)");
				break;

		}

		return $d;

	}

}
?>
