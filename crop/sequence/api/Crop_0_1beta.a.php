<?php
namespace sequence;

/**
 * Une espèce dans un itinéraire technique, avec sa conduite : écartements ou densité, mode de
 * semis, rendement attendu, et la répartition des variétés qu'on y met. C'est le modèle dont
 * series\Cultivation est l'exemplaire daté, et les deux portent les mêmes colonnes de conduite.
 *
 * L'itinéraire ne se change pas : une culture naît dans le sien, et une même espèce n'y figure
 * qu'une fois (UNIQUE sur sequence, plant). Déplacer une espèce d'un itinéraire à l'autre reviendrait
 * à la recréer, ce que l'appelant fait en deux appels s'il le veut.
 *
 * La répartition des variétés se poste sous `varieties` dans la forme où elle se lit, une part par
 * variété (`variety`, `partPercent`), et SliceLib::getInputFromList() la ramène aux listes
 * parallèles du formulaire, que SliceLib::prepare() lit. Une part dont `variety` est null prend la
 * variété inconnue du référentiel partagé (validateVarieties()).
 */
class Crop_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'production';
	public string $scopeUsage = 'sequence';

	public function __construct() {

		$this->list(
			'sequenceCropList',
			[
				'?sequence' => Crop::getValidator('sequence'),
				'?plant' => Crop::getValidator('plant')
			]
		);

		/**
		 * L'itinéraire se désigne par 'sequence' dans le corps et se charge avant la construction :
		 * CropLib::create() l'attend sur l'élément pour y rattacher la culture et recompter les espèces
		 * de l'itinéraire.
		 */
		$this->create('sequenceCrop');
		$this->read('sequenceCrop/{id}');
		$this->update('sequenceCrop/{id}');
		$this->delete('sequenceCrop/{id}');

		$this->listBy('sequenceCrop/{id}/flowsList', fn(\ApiData $data) => new FlowModel()
			->whereStructure($data->eStructure)
			->whereCrop($data->e));

		$this->element(
			'sequence\Crop',
			fn() => [
				'id',
				'sequence', 'plant',
				'startWeek', 'startAction',
				'distance', 'rows', 'rowSpacing', 'plantSpacing', 'density',
				'mainUnit', 'seedling', 'seedlingSeeds', 'yieldExpected',
				'varieties'
			],
			[
				// La correlation sert les deux sens : en sortie le second argument est l'élément, en
				// entrée la valeur brute du corps. Une closure qui ne typerait que l'élément ferait
				// une erreur fatale dès qu'un POST porte la propriété, `varieties` étant écrivable.
				'varieties' => fn(\ApiData $data, mixed $value, string $direction) => match($direction) {
					'out' => $data->exportCollection($value['cSlice']),
					'in' => self::getVarietiesInput($value)
				}
			]
		);

	}

	private static function getVarietiesInput(mixed $varieties): array {

		self::validateVarieties($varieties, new Slice());

		return SliceLib::getInputFromList($varieties, \series\Cultivation::PERCENT);

	}

	/**
	 * Une répartition, celle d'une série comprise (series\Cultivation_0_1betaApi), est une liste, et chaque part un objet qui
	 * dit sa variété, null pour une variété inconnue. Passées sous silence, une clé absente ou mal écrite (`variete`) et une
	 * variété vide feraient enregistrer cette variété inconnue à la place de celle que le client a choisie. SliceLib::prepare()
	 * lirait aussi la forme du formulaire, un objet de listes où une ligne vide vaut la variété inconnue.
	 *
	 * @param Slice|\series\Slice $eSlice Une part vide, du module dont la lecture donne les clés d'une part.
	 * @param string $list La répartition dans le corps, comme `cultivations[1].varieties`.
	 */
	public static function validateVarieties(mixed $varieties, Slice|\series\Slice $eSlice, string $list = 'varieties'): void {

		$properties = (self::getElement($eSlice->getModule(), $eSlice)['properties'])();

		$fw = new \FailWatch();

		if(is_array($varieties) === FALSE or array_is_list($varieties) === FALSE) {
			Crop::fail('varieties.list', [$list]);
			throw new \ResourceApiException($fw);
		}

		foreach($varieties as $position => $slice) {

			$entry = $list.'['.$position.']';

			if(is_array($slice) === FALSE) {
				Crop::fail('varieties.object', [$entry]);
				throw new \ResourceApiException($fw);
			}

			self::validateKeys(array_keys($slice), $properties, $entry);

			if(array_key_exists('variety', $slice) === FALSE or $slice['variety'] === '') {
				Crop::fail('varieties.variety', [$entry.'.variety']);
				throw new \ResourceApiException($fw);
			}

		}

	}

	/**
	 * Une étape d'implantation, celles d'une culture comprises (series\Series_0_1betaApi), porte un des noms que la référence
	 * publie. Passée sous silence, une étape mal écrite (`semis_direct`) laissait l'espèce sans son intervention.
	 *
	 * Une étape d'une autre implantation est refusée elle aussi, sauf sans semaine, pour un client qui envoie toujours les
	 * trois étapes. La construction l'écarte sans rien dire, la frise de l'écran postant aussi ses étapes cachées.
	 *
	 * @param array $implantation L'objet qui porte `seedling`, sans la clé quand le corps ne la donne pas.
	 * @param string $entry Les étapes dans le corps, comme `cultivations[1].actions`.
	 */
	public static function validateActions(array $actions, array $implantation, string $entry = 'actions'): void {

		self::validateKeys(array_keys($actions), array_keys(self::getActionsPublished()), $entry);

		// Une implantation absente ou inconnue est refusée par la construction, sous `seedling`. Une chaine vide y vaut null
		if(
			array_key_exists('seedling', $implantation) === FALSE or
			in_array($implantation['seedling'], [...Crop::model()->getPropertyEnum('seedling'), NULL, ''], TRUE) === FALSE
		) {
			return;
		}

		$fw = new \FailWatch();

		foreach(array_diff_key($actions, array_flip(\series\Cultivation::getImplantationActions($implantation['seedling'] ?: NULL))) as $fqn => $action) {

			$week = is_array($action) ? ($action['week'] ?? NULL) : $action;

			if($week !== NULL and $week !== '') {
				Crop::fail('actions.unavailable', [$entry.'.'.$fqn]);
			}

		}

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \ResourceApiException($fw));

	}

	private static function getActionsPublished(): array {
		return self::getFieldsPublished()['sequence\Crop']['actions']['properties'];
	}

	/** `year` mal écrit posait l'intervention l'année de l'itinéraire, et `week` mal écrit n'en créait aucune. */
	#[\Override]
	public function convertProperties(\ApiData $data, array $properties, \PropertyList $l): array {

		$actions = $data->body['actions'] ?? NULL;

		// Une valeur ou une étape qui n'est pas un objet est refusée par la construction (`Crop::actions.type`)
		if(in_array('actions', $properties) and is_array($actions)) {

			self::validateActions($actions, in_array('seedling', $properties) ? $data->body : ['seedling' => $data->e['seedling']]);

			foreach(array_filter($actions, is_array(...)) as $fqn => $action) {
				self::validateKeys(array_keys($action), array_keys(self::getActionsPublished()[$fqn]['properties']), 'actions.'.$fqn);
			}

		}

		return parent::convertProperties($data, $properties, $l);

	}

	public function load(\ApiData $data, array $routeInfo): void {

		parent::load($data, $routeInfo);

		if($routeInfo['requestRoute'] !== 'sequenceCrop') {
			return;
		}

		if(array_key_exists('sequence', $data->body) === FALSE) {
			throw new \ApiException('Missing sequence', 'missing_sequence', 400);
		}

		$eSequence = new SequenceModel()
			->select(Sequence::getSelection())
			->whereStructure($data->eStructure)
			->whereId($data->body['sequence'])
			->get();

		if($eSequence->empty()) {
			throw new \ApiException('Unknown sequence', 'unknown_sequence', 404);
		}

		$data->e['sequence'] = $eSequence;

	}

	/**
	 * La culture se relit avec les colonnes de son itinéraire, comme la page la charge
	 * (crop.p.php, applyElement()) : sa construction lit l'utilisation du sol de l'itinéraire, et
	 * CropLib::update() en recalcule les écartements.
	 */
	public function getSelection(\ModuleModel $m): array {

		$selection = Crop::getSelection();
		$selection['sequence'] = SequenceElement::getSelection();

		return $selection;

	}

	/**
	 * CropLib::update() ne recalcule les écartements que sur les cinq champs qui les disent, et la
	 * répartition des variétés ne se construit qu'avec l'espèce qu'elle répartit (Crop::properties()).
	 */
	public function getStandalonePropertiesUpdate(\ApiData $data): array {

		return [
			'group' => [
				['distance', 'density', 'rows', 'plantSpacing', 'rowSpacing'],
				['plant', 'varieties'],
			]
		] + parent::getStandalonePropertiesUpdate($data);

	}

	public function getList(\ApiData $data): CropModel {

		return $this->getNewModel($data)
			->whereSequence(fn() => $data->get('sequence'), if: $data->exists('sequence'))
			->wherePlant(fn() => $data->get('plant'), if: $data->exists('plant'));

	}

	public function getNewModel(\ApiData $data): CropModel {

		return new CropModel()
			->whereStructure($data->eStructure);

	}

	public function getNewElement(\ApiData $data): Crop {

		return new Crop([
			'structure' => $data->eStructure,
			'cSlice' => new \Collection()
		]);

	}

}
?>
