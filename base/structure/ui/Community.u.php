<?php
namespace structure;

class CommunityUi {

	public function __construct() {
		\Asset::css('structure', 'community.css');
	}

	/** L'écran du groupe, qui demande. */
	const POINT_COMMUNITY = 'community';

	/** L'écran de la ferme, qui accorde. */
	const POINT_PRODUCER = 'producer';

	/**
	 * Ce qu'un droit ouvre, dans les mots du groupe qui le demande ou de la ferme qui l'accorde.
	 *
	 * ⚠️ Publique parce que quatre écrans la lisent — le réglage du groupe, l'entrée d'une ferme,
	 * le panneau de la ferme et sa carte —, et qu'un droit nommé autrement d'un écran à l'autre
	 * ferait douter qu'il s'agit du même. Le second membre dit ce que le mot ne dit pas :
	 * « Production » seul ne porte pas la règle, et qui coche sans savoir ouvre les données de
	 * fermes qui ne sont pas les siennes.
	 */
	public static function getRightLabels(string $point = self::POINT_PRODUCER): array {

		// ⚠️ **Le nom ne change pas, la phrase si.** Le même texte ne peut pas dire à la fois ce
		// qu'un groupe demande et ce qu'une ferme donne : « votre plan de culture » n'a pas de sens
		// sur l'écran d'un groupe, et « le plan de culture de la ferme » en perd sur celui de la
		// ferme. Une seule table, deux colonnes de texte, le point de vue en argument — la source
		// reste unique, ce qui est ce qui a rendu la correction tenable en un endroit.
		//
		// ⚠️ Le système, le territoire et les ateliers n'y sont plus : depuis le 10/09/2026 ils
		// sont le socle, partagés dès le rattachement et sans case. Ce droit ne porte plus que ce
		// que la ferme **fait cette saison**.
		// ⚠️ **Les données de production n'ont pas de phrase mais une liste**, celle de
		// `$contents` plus bas : le nom reste générique pour accueillir d'autres productions que le
		// maraîchage, et c'est la liste qui dit ce que le droit ouvre aujourd'hui.
		$texts = [
			'shareProduction' => [
				self::POINT_COMMUNITY => '',
				self::POINT_PRODUCER => '',
			],
			'shareProductionExport' => [
				self::POINT_COMMUNITY => s("Copier les séries d'une ferme dans une autre, ou les télécharger au format CSV."),
				self::POINT_PRODUCER => s("Copier vos séries dans une autre ferme, ou les télécharger au format CSV."),
			],
		];

		// ⚠️ Le possessif suit le point de vue comme la phrase : « Mes données de production » est
		// juste sur l'écran de la ferme **parce que** l'écran est le sien, et désignerait des données
		// que le groupe n'a pas sur celui du groupe.
		$names = [
			'shareProduction' => [
				self::POINT_COMMUNITY => s("Données de production"),
				self::POINT_PRODUCER => s("Mes données de production"),
			],
			'shareProductionExport' => [
				self::POINT_COMMUNITY => s("Copie du plan de culture"),
				self::POINT_PRODUCER => s("Copie de mon plan de culture"),
			],
		];

		// ⚠️ **La liste dit ce que le droit ouvre, écrite depuis le code et non depuis la maquette.**
		// `shareProduction` ouvre `canRead()` et `canObserveProduction()` sur la ferme
		// (`Structure::sharesWithMemberCommunity()`), donc les entrées de Cultures que
		// `MenuLib::getCategories()` garde à qui n'analyse pas la production : le plan de culture
		// (`/ferme/{id}/series`), l'assolement et les rotations (`/assolement`, `/rotation`), les
		// itinéraires techniques et le plan de la ferme. Le planning, le prévisionnel financier, les
		// semences et plants et les analyses ont chacun leur propre porte et n'y figurent pas.
		$contents = [
			'shareProduction' => [
				s("Le plan de culture, avec les espèces, les variétés, les surfaces et les dates"),
				s("L'assolement et les rotations, planche par planche"),
				s("Les itinéraires techniques"),
				s("Le plan des parcelles"),
			],
		];

		$labels = [];

		foreach($names as $right => $name) {
			$labels[$right] = [$name[$point], $texts[$right][$point], $contents[$right] ?? []];
		}

		return $labels;

	}

	/**
	 * Les deux publics dans les mots du type de groupe.
	 *
	 * Le vocabulaire vient de `getText()` comme partout ailleurs dans ce chantier : une promotion
	 * dit « les formateurs » et « les autres étudiants » là où un réseau dit autre chose.
	 *
	 * ⚠️ **Une colonne qu'on coche nomme le geste, pas le public.** Au-dessus d'une case, « l'équipe
	 * du réseau » ne dit pas ce que cocher fait ; « Demander l'accès pour l'équipe du réseau » le dit.
	 * La carte, elle, ne permet rien : elle rend un état, et garde le nom du public seul.
	 */
	public static function getAudienceLabels(Structure $eStructure, bool $allow = FALSE, string $point = self::POINT_COMMUNITY): array {

		$class = StructureUi::getClass($eStructure);

		// Trois formes et non deux : le seul nom du public là où l'écran rend un état, le geste
		// demandé là où le groupe coche, le geste accordé là où la ferme coche. Confondre les deux
		// derniers ferait dire au groupe qu'il s'autorise lui-même, et à la ferme qu'elle demande
		// ce qu'elle est en train de donner.
		if($allow === FALSE) {
			$suffix = '';
		} else if($point === self::POINT_PRODUCER) {
			$suffix = 'Grant';
		} else {
			$suffix = 'Allow';
		}

		return [
			Community::STAFF => $class::getText($eStructure, 'audienceStaff'.$suffix),
			Community::MEMBER => $class::getText($eStructure, 'audienceMember'.$suffix),
		];

	}

	public static function url(Community $eCommunity): string {

		$eCommunity->expects(['fqn']);

		return self::domain().'/'.$eCommunity['fqn'];

	}

	public static function domain(bool $showProtocol = TRUE): string {

		return $showProtocol ? match(LIME_ENV) {
			ENV_DEV => 'http://'.StructureSetting::communityDomain(),
			ENV_PROD => 'https://'.StructureSetting::communityDomain(),
			// Ni la démo, ni le bac à sable, ni hier ne servent cet hôte : ses liens mènent à la page qui le dit, dont le « ? » absorbe la suite de l'adresse
			ENV_DEMO, ENV_SANDBOX, ENV_YESTERDAY => \Lime::getUrl().'/hors-demo?'
		} : StructureSetting::communityDomain();

	}

	/**
	 * Les bornes qu'un champ de nombre porterait s'il était rendu par le cadriciel.
	 *
	 * `$d->field` court-circuite `FormUi::dynamicField()`, qui les pose depuis le modèle
	 * (`framework/util/ui/Form.u.php:743-773`) : un champ composé écrit à la main les
	 * perd, et le navigateur refuse alors la saisie **avant** l'événement `submit` que
	 * `form.js` écoute — sans `step`, un facteur décimal ne peut pas être posté du tout,
	 * et l'échec est muet. Lues sur le modèle et jamais recopiées.
	 */
	public static function getNumberRange(string $property): array {

		[$min, $max] = Community::model()->getPropertyRange($property);

		$attributes = ['min' => $min, 'max' => $max];

		if(Community::model()->getPropertyType($property) === 'decimal') {
			$attributes['step'] = (string)(1 / pow(10, Community::model()->getPropertyDecimal($property)));
		}

		return $attributes;

	}

	/**
	 * Les départements du périmètre d'un réseau, écrits comme le menu de l'outil des aides les écrit,
	 * pour le champ du profil et pour sa recherche.
	 */
	public static function getDepartmentsAutocomplete(array $departments): array {

		return array_map(fn(string $department) => [
			'value' => $department,
			'itemText' => self::getDepartment($department),
			'itemHtml' => encode(self::getDepartment($department)),
		], $departments);

	}

	// Un département avec son numéro, comme on le cherche : « Meuse (55) ». Un code postal corse commence par « 20 » dans les
	// deux départements de l'ile, sans dire lequel.
	public static function getDepartment(string $department): string {

		if($department === '20') {
			return s("Corse (20)");
		}

		return SchoolLib::DEPARTMENTS[$department][0].' ('.$department.')';

	}

	public static function p(string $property): \PropertyDescriber {

		// ⚠️ Les droits prennent leur nom de la table des libellés et ne le recopient pas :
		// c'est ce nom-là qu'un refus doit citer, puisque c'est celui que l'écran affiche. Une
		// copie ici aurait divergé au premier renommage, comme la table des jetons l'a fait.
		$names = CommunityUi::getRightLabels(CommunityUi::POINT_COMMUNITY);

		$d = Community::model()->describer($property, [
			'quotationMinimum' => s("Nombre de fermes requis pour publier un prix"),
			'quotationTrimLow' => s("Prix écartés du calcul"),
			'quotationRatioHigh' => s("Prix très éloignés de la moyenne"),
			'quotationOutside' => s("Fermes non membres"),
			'fqn' => s("Adresse de la page du réseau"),
			'quotationHelp' => s("Mode d'emploi affiché en tête de votre page de saisie"),
			'quotationResponseMinimum' => s("Nombre minimal de prix demandés sur votre page de saisie"),
			'quotationRegion' => s("Région de comparaison"),
			'shareProduction' => $names['shareProduction'][0],
			'shareProductionExport' => $names['shareProductionExport'][0],
			'rules' => s("Les règles que les producteurs doivent accepter à l'entrée"),
			'learningOnlineConfirm' => s("Inscription à une formation en ligne"),
			'learningConditions' => s("Conditions de participation"),
			'learningSurveyIntro' => s("Texte en tête du questionnaire de satisfaction"),
			'learningVat' => s("TVA d'une place payée en ligne"),
			'learningAdvanceWaiting' => s("Places libérées données automatiquement à la liste d'attente"),
			'learningMailContact' => s("Adresse de contact du réseau dans les e-mails aux inscrits"),
			'learningMailPaid' => s("Recevoir un e-mail quand une place est payée en ligne"),
			'departments' => s("Périmètre d'intervention"),
		]);

		switch($property) {

			// ⚠️ Ces deux-là ne se masquent plus quand les relevés sont éteints : leur écran
			// n'existe alors plus du tout, l'interrupteur ayant rejoint le paramétrage du groupe.
			// Ils disent comment la mercuriale se comporte une fois allumée, pas si elle l'est.
			case 'quotationResponseMinimum' :
				$d->after = \util\FormUi::info(s("Une réponse qui en renseigne moins est refusée à la première étape."));
				break;

			case 'quotationMinimum' :
				$d->after = \util\FormUi::info(s("En dessous de ce nombre, la cotation n'est pas publiée. Le plancher est de cinq : plus bas, une ferme retrouve le prix des autres à partir du sien et de la moyenne."));
				break;

			// Les deux bornes dans un seul groupe, et le groupe nommé pour les deux : un refus
			// sur l'une ou sur l'autre se pose alors sur le champ qui le concerne, `data-wrapper`
			// se lisant en liste. Le describer de quotationTrimHigh n'est jamais demandé, son
			// champ étant rendu ici.
			case 'quotationTrimLow' :

				$d->wrapper = 'quotationTrimLow quotationTrimHigh';

				// Les bornes se lisent **avant** la fermeture et non dedans : `dynamicField()`
				// l'appelle par `Closure::call()` (`Form.u.php:522`), qui rebase la portée sur
				// `PropertyDescriber` — un `self::` y désignerait cette classe-là.
				$rangeLow = self::getNumberRange('quotationTrimLow');
				$rangeHigh = self::getNumberRange('quotationTrimHigh');

				$d->field = fn(\util\FormUi $form, Community $e) =>
					'<div class="flex-align-center flex-wrap">'.
						$form->inputGroup(
							$form->number('quotationTrimLow', $e['quotationTrimLow'], $rangeLow).
							$form->unit(s("% en bas"))
						).
						$form->inputGroup(
							$form->number('quotationTrimHigh', $e['quotationTrimHigh'], $rangeHigh).
							$form->unit(s("% en haut"))
						).
					'</div>';

				break;

			case 'quotationRegion' :
				$d->field = 'select';
				$d->placeholder = s("Pas de comparaison régionale");
				break;

			case 'quotationOutside' :
				$d->field = 'yesNo';
				$d->labelAfter = \util\FormUi::info(s("Les fermes non membres qui partagent leurs prix avec la mercuriale générale, dans les départements de la collecte. Ce réglage vaut par défaut pour chaque nouvelle collecte, que vous pouvez ensuite régler à part."));
				break;

			// ⚠️ **Ni `field` ni `attributes` sur les trois droits de partage** : ils ne se rendent
			// plus par un groupe dynamique. Le tableau droit × public de `StructureCommunityUi`
			// les porte tous les trois d'un coup, parce qu'un droit se donne **à quelqu'un** et
			// qu'une case par droit ne sait pas dire à qui. Le describer garde leur libellé, qui
			// sert encore aux messages d'erreur.

			// Dans l'ordre de la planche validée : les deux régimes simples, puis le défaut, qui les
			// combine selon la réponse de la personne.
			case 'learningOnlineConfirm' :

				$d->field = 'radio';
				$d->required = TRUE;

				$d->values = [
					Community::IMMEDIATE => \util\FormUi::radioOption(s("Acquise tout de suite"), s("La personne est inscrite dès l'envoi du formulaire et peut commencer.")),
					Community::ALWAYS => \util\FormUi::radioOption(s("Demande à confirmer"), s("Vous confirmez chaque inscription vous-même.")),
					Community::FUNDING => \util\FormUi::radioOption(s("Demande à confirmer en cas de financement"), s("Vous confirmez l'inscription des personnes qui demandent une prise en charge. Les autres sont inscrites dès l'envoi.")),
				];

				break;

			// Les taux suivent le pays du réseau, que la ligne ne porte pas : l'écran les pose (`$d->values`).
			case 'learningVat' :
				$d->field = 'select';
				$d->placeholder = s("Exonérée, pour un organisme public ou reconnu par l'administration");
				break;

			// Après la clôture d'une date, une place libérée se donne à la main (`\learning\DateEnrollmentUi::hasWaitingAdvance()`).
			case 'learningAdvanceWaiting' :
				$d->field = 'yesNo';
				$d->labelAfter = \util\FormUi::info(s("Jusqu'à la clôture des inscriptions de chaque date."));
				break;

			case 'learningMailContact' :
				$d->field = 'yesNo';
				break;

			// Les e-mails que ce réglage ne retient pas (`\payment\LinkLib::isStructureMailed()`)
			case 'learningMailPaid' :
				$d->field = 'yesNo';
				$d->labelAfter = \util\FormUi::info(s("Vous recevez toujours un e-mail quand un paiement ou une place payée est à vérifier."));
				break;

			case 'fqn' :
				$d->field = fn(\util\FormUi $form, Community $e) => $form->inputGroup(
					$form->addon(CommunityUi::domain(FALSE).'/').
					$form->text('fqn', $e['fqn'])
				);
				$d->after = \util\FormUi::info(s("Uniquement des chiffres, des lettres ou des tirets"));
				break;

			// Une liste de codes et non d'éléments : le describer d'une autocomplétion multiple ne
			// reprend que des collections, le champ s'écrit donc par l'autocomplétion elle-même, et
			// le groupe se nomme d'après la propriété, que l'autocomplétion ne lui donne pas.
			case 'departments' :
				$d->wrapper = 'departments';
				$d->group = ['id' => 'community-departments'];
				$d->field = function(\util\FormUi $form, Community $e): string {

					[
						'query' => $query,
						'results' => $results,
					] = $form->autocomplete('departments[]', '/structure/community:queryDepartments', ['id' => $e['structure']['id']], NULL, CommunityUi::getDepartmentsAutocomplete($e['departments']), FALSE, FALSE, [
						'placeholder' => s("Nom ou numéro du département"),
						'data-autocomplete-width' => 'group',
						'data-structure-departments' => 'true',
					]);

					return $form->inputGroup($form->addon(\Asset::icon('geo-fill')).$query).$results;

				};
				break;

		}

		return $d;

	}

}
?>
