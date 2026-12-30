<?php
namespace search;

/**
 * « Chercher une page » : les écrans du menu qu'une structure ouvre au membre, trouvés par leur nom depuis
 * le pied de la colonne ou la loupe de la barre du haut.
 *
 * Le package ne tient aucune liste d'écrans : chaque entrée vient des règles qui rendent le menu
 * (`structure\MenuUi`, `dashboard\PilotageUi`) ou d'un package qui répond à l'événement `getSearchEntries`.
 */
class SearchSetting extends \Settings {

	/** Au-delà, le texte cherché est coupé : aucun nom d'écran n'approche cette longueur. */
	const QUERY_MAX_LENGTH = 100;

	/** Les résultats montrés avant « Voir les N autres » (planche, tour 2, L2). */
	const RESULTS_FIRST = 8;

	/**
	 * La formation du réseau des tutoriels qui apprend à créer son outil avec une IA, sur l'API : un tutoriel
	 * publié comme les autres, que la recherche d'une structure ne lit pas, parce qu'elle mène aux écrans et à
	 * l'aide du logiciel : la page la passe à `LessonLib::getWrittenTutorial()`. NULL : aucune formation écartée.
	 * Une propriété et non une constante : un test y pose une formation du décor le temps d'une méthode.
	 */
	public static ?int $courseBuild = self::COURSE_BUILD;

	#[\ClosedSource]
	const ?int COURSE_BUILD = NULL;

	/**
	 * Le drapeau qui ouvre « Chercher une page » : en dev seulement, nulle part ailleurs tant qu'elle n'est pas
	 * ouverte à tous (décidé le 24/12/2026).
	 */
	const ENABLED = (LIME_ENV === ENV_DEV);

	/**
	 * ⚠️ Une closure et non une lecture directe de `ENABLED` : une constante se définit une fois par processus, et
	 * seule une closure laisse un test éprouver le côté fermé, celui de la production.
	 */
	public static \Closure $enabled;

	/**
	 * La recherche n'existe que sous le gabarit d'une ferme : un groupe, un réseau et une AMAP ont leur
	 * propre colonne, sans univers. La route et le gabarit lisent ce seul prédicat : la loupe et le champ du
	 * pied ne paraissent pas là où la page refuse.
	 *
	 * La barrière du type tient ici et non dans la closure : un test qui remplace `$enabled` ne la fait pas tomber.
	 */
	public static function isEnabled(\structure\Structure $eStructure): bool {

		$eStructure->expects(['type']);

		return (
			($eStructure->isProducer() or $eStructure->isShop()) and
			(self::$enabled)($eStructure)
		);

	}

}

SearchSetting::$enabled = fn(\structure\Structure $eStructure): bool => SearchSetting::ENABLED;
?>
