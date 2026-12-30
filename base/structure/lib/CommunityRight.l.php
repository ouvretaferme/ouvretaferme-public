<?php
namespace structure;

/**
 * Ce qu'un groupe peut demander aux fermes qui le rejoignent, et à qui.
 *
 * ⚠️ **Un droit n'est pas un booléen, c'est un public.** Une ferme peut ouvrir sa production à
 * l'équipe qui anime le groupe sans l'ouvrir aux autres fermes, et l'inverse. Les colonnes portent
 * donc un `set(STAFF, MEMBER)` et non un `bool` — une colonne par droit, quel que soit le nombre de
 * publics, parce que d'autres droits viendront et qu'une colonne par couple droit-public en
 * demanderait deux à chaque fois.
 *
 * ⚠️ **Des régimes et non un booléen, et c'est ce qui justifie ce fichier.** La déclaration
 * qu'il remplace (`CommunityFeatureLib::TYPES['shares']`) ne savait dire que « demandable » ou
 * non : l'obligation de partager en formation vivait donc en dur dans `Structure::hasCommunityShare()`,
 * hors de toute déclaration, invisible à qui lisait la table. Un `if` sur `communityType` ailleurs
 * dans le produit est le signe qu'un cas manque ici, où il s'ajoute en régime.
 */
class CommunityRightLib {

	/** Ce type de groupe n'a pas ce droit : il n'apparaît nulle part, pas même barré. */
	const ABSENT = 'absent';

	/** Accordé d'office à tous les publics du droit, affiché en lecture avec sa raison. */
	const IMPOSED = 'imposed';

	/** Le groupe demande, et la ferme accorde à l'intérieur de ce qui est demandé. */
	const OPTIONAL = 'optional';

	/**
	 * Les publics d'un droit, dans l'ordre où les écrans les montrent.
	 *
	 * L'équipe d'abord : c'est elle qui anime, et c'est le public que la ferme accorde le plus
	 * volontiers. Les valeurs sont celles du `set` des deux tables, engendrées dans les `.m.php`.
	 */
	const AUDIENCES = [Community::STAFF, Community::MEMBER];

	/**
	 * La mise en route d'un réseau ne demande la production des fermes que si Maraîchage est allumé.
	 *
	 * ⚠️ Parmi les entrées de `CommunityFeatureLib::FEATURES`, c'est la seule qui lit ces droits
	 * (`CommunityAction::prepareVegetable()`). Les relevés de prix lisent `Affiliation.contributesQuotation`,
	 * que la ferme règle depuis ses prix et qui n'est pas un droit de cette table, et les formations n'en
	 * lisent aucun. L'onglet Fermes et sa comparaison (`prepareCompare()`) les lisent aussi, mais ils sont
	 * le socle de tout réseau et ne sont pas une fonctionnalité qu'on allume : la question reste
	 * posée par le paramétrage, et un réseau qui n'a allumé que ses formations n'a pas à y répondre
	 * au démarrage (décidé le 12/10, Q2 A de la mise en route). La règle ne vaut que
	 * pour le réseau : un groupe de formation garde son parcours, et lui ajouter cette condition est
	 * une décision.
	 */
	const START_WITH_VEGETABLE = [
		Structure::NETWORK => ['hasCommunityVegetable'],
	];

	/**
	 * Chaque droit, et ce que chaque type de groupe en fait.
	 *
	 * ⚠️ **La clé est le nom de la colonne**, sur `structureCommunity` comme sur
	 * `structureAffiliation`, qui la portent sous le même nom. Un second vocabulaire aurait demandé
	 * une table d'appariement, donc un inventaire de plus à tenir juste ; c'est aussi ce qui permet
	 * à la sentinelle de vérifier que la colonne existe encore.
	 *
	 * Cinq clés facultatives disent ce qu'un `if` sur le nom du droit dirait ailleurs, et que
	 * personne ne retrouverait en lisant cette table :
	 * - `audiencesTo` : par type de groupe où le droit est au choix, les publics qu'il peut y
	 *   recevoir, `AUDIENCES` sinon. Le groupe ne les demande, et la ferme ne les accorde,
	 *   qu'à l'intérieur de cette liste, et un bit resté en base hors d'elle n'ouvre rien ;
	 * - `reach` : par type de groupe, puis par public de celui qui a apporté la ferme, les publics
	 *   que la ferme peut atteindre. Un public qui n'y figure pas atteint tous les publics
	 *   accordés. La portée suit le rôle **courant** de l'apporteur et non celui qu'il avait au
	 *   rattachement : un étudiant devenu administrateur ouvre ses fermes à tout le groupe ;
	 * - `imposedTo` : par type de groupe où le droit est imposé, les publics qui le reçoivent,
	 *   ceux du droit sinon. Contrairement à `reach`, la réponse ne dépend pas de qui a apporté la
	 *   ferme ;
	 * - `startWith` : par type de groupe, les fonctionnalités dont l'une au moins doit être
	 *   allumée pour que la mise en route pose ce droit. Le paramétrage le pose toujours : la clé
	 *   dit quand la question vaut d'être posée au démarrage, pas ce que le groupe peut demander ;
	 * - `uncheckedAtJoin` : les types de groupe où ce droit est éteint sur le formulaire d'une ferme
	 *   qui entre, même quand le groupe le demande. Allumé sinon.
	 */
	const RIGHTS = [

		// ⚠️ Imposé en formation, et sur les deux publics : la ferme ne choisit rien. Ce qui
		// atteint les étudiants se règle par `reach`, et non par le régime, parce que la réponse
		// dépend de qui a apporté la ferme et pas de ce qu'elle accorde.
		'shareProduction' => [
			'types' => [
				Structure::NETWORK => self::OPTIONAL,
				Structure::EDUCATION => self::IMPOSED,
				Structure::ACCOUNTING => self::ABSENT,
			],
			// Dans un réseau, seule l'équipe lit la production des fermes : les producteurs ne se
			// lisent plus entre eux (décidé le 2026-12-17).
			'audiencesTo' => [
				Structure::NETWORK => [Community::STAFF],
			],
			// L'équipe d'un réseau demande l'accès, et la ferme l'ouvre elle-même (décidé le 2026-12-23).
			'uncheckedAtJoin' => [Structure::NETWORK],
			'startWith' => self::START_WITH_VEGETABLE,
			// Les étudiants ne se lisent pas entre eux : une ferme apportée par un étudiant
			// n'atteint que l'équipe, celle de l'équipe atteint tout le groupe (décidé
			// le 25/09/2026, « retire le droit, les étudiants ne se voient pas entre eux »).
			'reach' => [
				Structure::EDUCATION => [
					Community::MEMBER => [Community::STAFF],
				],
			],
		],

		// ⚠️ Imposé en formation, et aux seuls formateurs (décidé le 27/09/2026) : les étudiants ne
		// copient rien. Le régime imposé ne lit pas la colonne, que la migration du 09/09/2026 a
		// éteinte. Absent d'un réseau depuis le 2026-12-17, où personne ne copie plus le plan de
		// culture d'une autre ferme.
		'shareProductionExport' => [
			'types' => [
				Structure::NETWORK => self::ABSENT,
				Structure::EDUCATION => self::IMPOSED,
				Structure::ACCOUNTING => self::ABSENT,
			],
			'imposedTo' => [
				Structure::EDUCATION => [Community::STAFF],
			],
		],

	];

	/**
	 * Ce que ce type de groupe fait de ce droit.
	 *
	 * ⚠️ Répond pour **toute** chaîne et non pour les seules clés déclarées : le nom vient parfois
	 * d'un POST, et le refus est ce que l'appelant attend d'une valeur forgée — pas une exception
	 * sur une clé absente.
	 */
	public static function getRegime(Structure $eStructureCommunity, string $right): string {

		$eStructureCommunity->expects(['type', 'communityType']);

		if(array_key_exists($right, self::RIGHTS) === FALSE) {
			return self::ABSENT;
		}

		if($eStructureCommunity['type'] !== Structure::COMMUNITY or $eStructureCommunity['communityType'] === NULL) {
			return self::ABSENT;
		}

		return self::RIGHTS[$right]['types'][$eStructureCommunity['communityType']];

	}

	/**
	 * Ce droit existe-t-il sur ce groupe, imposé ou au choix ?
	 *
	 * ⚠️ La comparaison porte sur ce qui **ouvre**, jamais sur ce qui refuse. Écrite `!== ABSENT`,
	 * elle traiterait toute valeur inconnue comme ouvrante : un quatrième régime ajouté demain, ou
	 * une faute de frappe dans la table, ouvrirait le droit au type qui ne devait pas l'avoir. La
	 * forme ci-dessous se trompe dans l'autre sens, et un manque se voit quand un accès de trop ne
	 * se voit pas.
	 */
	public static function accepts(Structure $eStructureCommunity, string $right): bool {

		return in_array(self::getRegime($eStructureCommunity, $right), [self::IMPOSED, self::OPTIONAL], TRUE);

	}

	/**
	 * La mise en route de ce groupe pose-t-elle ce droit ?
	 *
	 * Ne dit rien de ce que le groupe peut demander : `accepts()` en décide, et le paramétrage le
	 * pose toujours. Un type que `startWith` ne nomme pas pose le droit dès qu'il l'a.
	 */
	public static function acceptsStart(Structure $eStructureCommunity, string $right): bool {

		if(self::accepts($eStructureCommunity, $right) === FALSE) {
			return FALSE;
		}

		$features = self::RIGHTS[$right]['startWith'][$eStructureCommunity['communityType']] ?? [];

		if($features === []) {
			return TRUE;
		}

		foreach($features as $feature) {

			if(CommunityFeatureLib::has($eStructureCommunity, $feature)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Ce droit se règle-t-il par le groupe ?
	 */
	public static function isOptional(Structure $eStructureCommunity, string $right): bool {

		return self::getRegime($eStructureCommunity, $right) === self::OPTIONAL;

	}

	/**
	 * Ce qu'écrit une bascule de la ferme : les publics du droit touché, un public ajouté ou retiré.
	 */
	public static function getGrantChange(string $right, int $audience, bool $on, \Closure $granted): array {

		$audiences = $on
			? [...$granted($right), $audience]
			: array_diff($granted($right), [$audience]);

		return [$right => array_values(array_unique($audiences))];

	}

	/**
	 * Les publics de ce droit sur ce type de groupe : ceux que `audiencesTo` lui donne, les deux sinon.
	 *
	 * ⚠️ C'est cette liste, et non `AUDIENCES`, qui dit ce qu'un écran propose et ce qu'une
	 * bascule accepte. `AUDIENCES` reste la liste des bits que la colonne peut porter, pour
	 * les recopies qui ne jugent rien.
	 */
	public static function getTypeAudiences(Structure $eStructureCommunity, string $right): array {

		$eStructureCommunity->expects(['communityType']);

		return self::RIGHTS[$right]['audiencesTo'][$eStructureCommunity['communityType']] ?? self::AUDIENCES;

	}

	/**
	 * Le public auquel un rôle appartient dans un groupe.
	 *
	 * ⚠️ Deux publics et pas trois : tout rôle est de l'un ou de l'autre, et la partition est celle
	 * de `Role::isStaff()`, tranchée le 09/09/2026. Un rôle neuf tombe donc du côté des
	 * producteurs, ce qui est le sens le plus restrictif — un droit accordé à l'équipe ne s'étend
	 * pas à un rôle dont personne n'a encore dit s'il l'anime.
	 */
	public static function getAudience(Role $eRole): int {

		return $eRole->isStaff() ? Community::STAFF : Community::MEMBER;

	}

	/**
	 * Ce que porte une colonne de droit, quel que soit le régime du type.
	 *
	 * ⚠️ **`IMPOSED` ne lit pas la colonne.** Un groupe de formation partage la production parce
	 * qu'il est un groupe de formation, pas parce qu'une case est cochée : la colonne y vaut ce
	 * qu'elle veut, souvent zéro, et la lire ferait dire non à ce que le type impose. C'est
	 * exactement le défaut que `hasCommunityShare()` rattrapait par un `if` sur le type.
	 */
	public static function getGranted(Structure $eStructureCommunity, string $right, \Set $granted): array {

		return match(self::getRegime($eStructureCommunity, $right)) {

			self::ABSENT => [],
			self::IMPOSED => self::getImposedAudiences($eStructureCommunity, $right),
			self::OPTIONAL => array_values(array_filter(
				self::getTypeAudiences($eStructureCommunity, $right),
				fn(int $audience) => $granted->value($audience)
			))

		};

	}

	/**
	 * Les publics pour lesquels ce groupe **demande** ce droit.
	 *
	 * ⚠️ La colonne ne se lit que sous `OPTIONAL`, et c'est pour cela que cette méthode existe à
	 * côté de `getGranted()` : sous `IMPOSED` il n'y a rien à lire, et sous `ABSENT` l'élément
	 * n'est peut-être même pas un groupe. Lire avant de savoir sous quel régime on est ferait
	 * chercher une colonne sur une ferme.
	 */
	public static function getAsked(Structure $eStructureCommunity, string $right): array {

		return match(self::getRegime($eStructureCommunity, $right)) {

			self::ABSENT => [],
			self::IMPOSED => self::getImposedAudiences($eStructureCommunity, $right),
			self::OPTIONAL => self::getGranted($eStructureCommunity, $right, $eStructureCommunity->community()[$right])

		};

	}

	/**
	 * Les publics allumés d'avance quand une ferme entre dans ce groupe : ceux qu'il demande, aucun pour un droit que
	 * `uncheckedAtJoin` laisse à la ferme. `AffiliationLib::create()` les écrit quand l'appelant ne passe aucun choix.
	 */
	public static function getPrechecked(Structure $eStructureCommunity, string $right): array {

		$eStructureCommunity->expects(['communityType']);

		if(in_array($eStructureCommunity['communityType'], self::RIGHTS[$right]['uncheckedAtJoin'] ?? [], TRUE)) {
			return [];
		}

		return self::getAsked($eStructureCommunity, $right);

	}

	/**
	 * Les publics qui reçoivent ce droit là où le type l'impose.
	 */
	private static function getImposedAudiences(Structure $eStructureCommunity, string $right): array {

		return self::RIGHTS[$right]['imposedTo'][$eStructureCommunity['communityType']] ?? self::getTypeAudiences($eStructureCommunity, $right);

	}

	/**
	 * Ce groupe demande-t-il ce droit, à un public au moins ?
	 */
	public static function isAsked(Structure $eStructureCommunity, string $right): bool {

		return self::getAsked($eStructureCommunity, $right) !== [];

	}

	/**
	 * Ce droit est-il ouvert à ce public sur ce groupe ?
	 *
	 * `$audiencesBringing` porte les publics de ceux qui ont apporté la ferme au groupe, union
	 * sur ses rattachements : la ferme accorde, mais c'est la portée de l'apporteur qui dit
	 * jusqu'où l'accord va. Le paramètre est obligatoire pour qu'aucun appelant n'ouvre une
	 * lecture sans s'être demandé qui a apporté la ferme.
	 */
	public static function grants(Structure $eStructureCommunity, string $right, \Set $granted, int $audience, array $audiencesBringing): bool {

		return (
			in_array($audience, self::getGranted($eStructureCommunity, $right, $granted), TRUE) and
			self::reaches($eStructureCommunity, $right, $audience, $audiencesBringing)
		);

	}

	/**
	 * Ce public lit-il les ateliers, les surfaces et le système de culture de cette ferme ?
	 *
	 * L'équipe d'un réseau les lit toujours, que la ferme partage ou non sa production (décidé le 2026-12-24). Le plan de
	 * culture garde sa porte, `grants()` sur `shareProduction`, que la ferme seule ouvre. Ailleurs, et pour un producteur
	 * du réseau, les ateliers suivent ce même droit.
	 */
	public static function readsSystem(Structure $eStructureCommunity, \Set $granted, int $audience, array $audiencesBringing): bool {

		return (
			($eStructureCommunity->isNetwork() and $audience === Community::STAFF) or
			self::grants($eStructureCommunity, 'shareProduction', $granted, $audience, $audiencesBringing)
		);

	}

	/**
	 * Une ferme apportée par ces publics atteint-elle ce public, indépendamment de ce qu'elle accorde ?
	 */
	public static function reaches(Structure $eStructureCommunity, string $right, int $audience, array $audiencesBringing): bool {

		$reach = self::RIGHTS[$right]['reach'][$eStructureCommunity['communityType']] ?? [];

		foreach($audiencesBringing as $audienceBringing) {

			if(in_array($audience, $reach[$audienceBringing] ?? self::AUDIENCES, TRUE)) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * La portée de ce droit dépend-elle, sur ce groupe, de qui a apporté la ferme ?
	 */
	public static function restrictsReach(Structure $eStructureCommunity, string $right): bool {

		return (self::RIGHTS[$right]['reach'][$eStructureCommunity['communityType']] ?? []) !== [];

	}

	/**
	 * Les droits que ce groupe porte, dans l'ordre de la déclaration.
	 *
	 * L'ordre est celui des écrans : il vaut mieux qu'il vienne d'un seul endroit, sinon deux
	 * tableaux qui montrent les mêmes droits les rangent différemment.
	 */
	public static function getRights(Structure $eStructureCommunity): array {

		return array_values(array_filter(
			array_keys(self::RIGHTS),
			fn(string $right) => self::accepts($eStructureCommunity, $right)
		));

	}

}
?>
