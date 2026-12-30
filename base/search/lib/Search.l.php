<?php
namespace search;

/**
 * Le texte cherché par « Chercher une page », tel que les deux routes le lisent.
 *
 * Le rapprochement des mots et des entrées vit dans `SearchUi` : les entrées sont des libellés du menu, que
 * seule une Ui construit, et la page qui les préparerait instancierait les Ui du menu avant le gabarit, dont
 * les scripts passeraient alors après ceux du menu.
 */
class SearchLib {

	/** Le texte cherché tel que la page le garde : sans espace autour, et coupé à sa longueur maximale. */
	public static function getQuery(?string $query): string {

		return mb_substr(trim($query ?? ''), 0, SearchSetting::QUERY_MAX_LENGTH);

	}

	/**
	 * Le texte porte-t-il un mot à chercher : sans lettre ni chiffre, il n'en a aucun (`SearchUi::getQueryWords()`) et
	 * rien ne se trouve, la page n'a donc rien à lire. Le texte garde sa forme pour la phrase « rien trouvé ».
	 */
	public static function hasWord(string $query): bool {

		return (SearchUi::getQueryWords($query) !== []);

	}

}
?>
