<?php
namespace quotation;

/**
 * Ce que la page de méthode explique, et pourquoi elle existe.
 *
 * Des relevés de prix se contestent : un producteur qui trouve le prix trop bas veut
 * savoir d'où il sort avant de croire qu'il se trompe. Sans cette page, la seule
 * réponse possible serait « c'est le calcul », ce qui n'en est pas une.
 *
 * Le texte y est donc écrit pour être opposable, pas pour rassurer : il dit ce
 * qu'on ne publie pas et pourquoi, autant que ce qu'on publie.
 */
class MethodUi {

	public function __construct() {
		\Asset::css('quotation', 'quotation.css');
	}

	public function get(\structure\Structure $eStructure, array $filters): string {

		$table = new TableUi();

		$h = '<div>';

			$h .= '<h3>'.s("D'où viennent les chiffres").'</h3>';
			$h .= '<p>'.s("Chaque prix publié est tiré de ce que les producteurs déclarent et de ce que leurs ventes montrent sur les 30 derniers jours.").'</p>';

			// Le détail du calcul, et pas seulement son principe : cette page existe pour
			// qu'un producteur qui conteste un prix puisse remonter jusqu'à ce qui l'a
			// fabriqué. Une méthode qu'on résume ne s'oppose à personne.
			$h .= '<p>'.s("Un prix est calculé à partir de trois sources. Le prévisionnel financier peut les compléter, mais il ne suffit jamais à lui seul.").'</p>';
			$h .= '<ul>';
				$h .= '<li>'.s("<b>Ce qu'un producteur a saisi</b> dans les relevés. Un prix saisi par un producteur est valable {months} mois, après quoi il faut le reconfirmer.", ['months' => QuotationSetting::VALIDITY_MONTHS]).'</li>';
				$h .= '<li>'.s("<b>Ce que ses ventes montrent</b> sur {days} jours. C'est un prix de marché, celui auquel le producteur a vendu, et non un tarif affiché.", ['days' => QuotationSetting::SALES_WINDOW]).'</li>';
				// `ReferenceLib::getCatalogues()`, qui ne tient lieu de prix saisi qu'à défaut de saisie
				$h .= '<li>'.s("<b>Le prix de ses produits</b>, quand il n'a rien saisi dans les relevés.").'</li>';
			$h .= '</ul>';

			// La convention d'assiette est la même sur le déclaré et sur le constaté
			// (`ReferenceLib::getSales()` : TTC au particulier, HT au pro). C'est ce
			// qui rend les deux comparables ligne à ligne, donc mélangeables sans
			// correction — et c'est exactement ce qu'un lecteur vient vérifier ici.
			$h .= '<p>'.s("Tous ces prix sont comptés <b>TTC en vente directe et HT en magasin</b>.").'</p>';

			$h .= '<p>'.s("Un premier prix est calculé sur les prix déclarés, un second sur les ventes. Pour chacun, les 10 % de prix les plus bas et les 10 % les plus hauts sont écartés avant de faire la moyenne, pour qu'une unité mal choisie ne fausse pas le résultat.").'</p>';
			$h .= '<p>'.s("Les deux prix sont ensuite combinés au prorata du nombre de producteurs de chaque côté. Une cotation où trente producteurs déclarent et cinq vendent dépend donc surtout des prix déclarés, et l'inverse est vrai aussi.").'</p>';
			$h .= '<p>'.s("Enfin, le prévisionnel financier est pris en compte uniquement là où l'échantillon est mince, et son poids tombe à zéro dès que {threshold} producteurs sont réunis sur les autres critères.", ['threshold' => QuotationSetting::FORECAST_THRESHOLD]).'</p>';

			$h .= '<br/>';

			$h .= '<h3>'.s("Ce qui n'est pas publié").'</h3>';
			// Deux seuils et non un : le national puise dans tout le panel, le local
			// dans un vivier dix fois plus mince. N'annoncer que le premier rendait la
			// page fausse précisément là où le lecteur regarde — sa région.
			$h .= '<p>'.s("Aucun prix national n'est publié tant que {minimum} producteurs n'ont pas fourni de prix, et {minimumLocal} sur une région, où le vivier est plus mince. Une moyenne calculée sur deux producteurs ne veut rien dire. Le nombre de producteurs manquants n'est pas affiché non plus, car sur une petite zone, le compte exact désignerait quelqu'un.", [
				'minimum' => ReferenceLib::MINIMUM,
				'minimumLocal' => ReferenceLib::MINIMUM_LOCAL,
			]).'</p>';
			$h .= '<p>'.s("Un producteur compte dès qu'un de ses prix entre dans le calcul, qu'il l'ait transmis lui-même, qu'il vienne de ses ventes réelles ou du prix de ses produits.").'</p>';

			$h .= '<br/>';

			$h .= '<h3>'.s("La fourchette de prix prise en compte").'</h3>';
			$h .= '<p>'.s("Elle couvre les prix pratiqués entre le premier et le neuvième décile. Les 10 % les plus bas et les 10 % les plus hauts sont écartés, pour qu'une unité mal choisie ou une erreur ne fausse pas la fourchette.").'</p>';

		$h .= '<br/>';

			$h .= '<h3>'.s("L'indice de confiance").'</h3>';
			$h .= '<p>'.s("Les barres à côté d'un prix disent la solidité de la mesure. Elles tiennent compte du nombre de producteurs, du fait que le prix soit recoupé ou non par les ventes réelles, de l'ancienneté des déclarations, et de la part du prévisionnel dans le résultat.").'</p>';
			$h .= '<p>'.s("Elles n'apparaissent que là où elles distinguent quelque chose : quand la plupart des cotations d'une zone ont le même indice, il n'est affiché que sur les autres. Si cet indice commun est faible, une mention en tête de liste le dit une fois.").'</p>';

			$h .= '<div class="util-confidence-levels">';

				foreach([3 => s("Solide"), 2 => s("Correcte"), 1 => s("Fragile")] as $level => $name) {

					$h .= '<div class="util-confidence-level">';
						$h .= $table->getConfidenceMark($level);
						$h .= '<b>'.$name.'</b>';
						$h .= '<span>'.encode(QuotationSetting::getConfidenceLabel($level)).'</span>';
					$h .= '</div>';

				}

			$h .= '</div>';

		$h .= '<br/>';

			$h .= '<h3>'.s("La réciprocité").'</h3>';
			$h .= '<p>'.s("La fourchette des prix pratiqués, votre position dans cette fourchette et le détail par région sont réservés aux producteurs qui transmettent les leurs. Un prix confirmé compte pendant {months} mois, puis il faut le confirmer à nouveau.", [
				'months' => QuotationSetting::VALIDITY_MONTHS,
			]).'</p>';

			$h .= '<h3>'.s("Évolutions méthodologiques").'</h3>';
			$h .= '<p>'.s("Quand plus de producteurs participeront aux relevés de prix, la méthode évoluera :").'</p>';
			$h .= '<ul>';
				$h .= '<li>'.s("Plus de poids aux ventes réelles").'</li>';
				$h .= '<li>'.s("Une période plus courte pour les ventes prises en compte").'</li>';
				$h .= '<li>'.s("Le prévisionnel financier retiré du calcul").'</li>';
			$h .= '</ul>';
			$h .= '<p>'.s("Les prix passés seront alors recalculés avec la nouvelle méthode, et l'équipe de Ouvretaferme en préviendra les utilisateurs des relevés de prix.").'</p>';

		$h .= '</div>';

		$urlData = \main\SiteUi::getSitePage('data');

		if($urlData !== NULL) {
			$h .= '<br />';
			$h .= '<a href="'.$urlData.'">'.s("En savoir plus sur le traitement des données").'</a>';
		}

		return $h;

	}

}
?>
