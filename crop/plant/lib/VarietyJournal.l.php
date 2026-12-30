<?php
namespace plant;

/**
 * Le journal des décisions prises sur le référentiel de variétés.
 *
 * L'état, c'est la base — `reference\PlantVariety` et `reference\PlantVarietyName`. Le journal
 * ne la double pas : il porte les décisions, une ligne chacune, pour qu'elles se
 * rejouent d'un environnement à l'autre. Arbitrer sur une copie de travail puis
 * appliquer en production n'a pas d'autre chemin.
 *
 * Ce n'est donc pas une sauvegarde et il ne prétend pas reconstruire le
 * référentiel à partir de rien : une base vierge se peuple par restauration, pas
 * en rejouant un fichier. Ce qu'il garantit, c'est qu'une décision prise quelque
 * part puisse être portée ailleurs, et relue dans un diff avant de l'être.
 *
 * Chaque ligne décrit un **état voulu**, jamais un geste :
 *
 *   ['reference', 'tomate', 'tomate-teton-venus', 'Teton de Venus']
 *       cette référence existe sur cette espèce et porte ce nom
 *
 *   ['graphie', 'tomate', 'tomate-teton-venus', 'Tomate tétons de vénus']
 *       ce nom saisi revient à cette référence
 *
 *   ['fusion', 'tomate', 'tomate-teton-venus-jaune', 'tomate-teton-venus']
 *       cette référence est repliée sur celle-là
 *
 *   ['retrait', 'tomate', 'tomate-teton-venus', 'Tétons de Vénus Yellow']
 *       ce nom ne revient plus à cette référence
 *
 *   ['detachement', 'tomate', 'tomate-teton-venus', 'Tétons de Vénus Yellow']
 *       les variétés de structure qui portent ce nom ne sont plus rattachées à
 *       cette référence, et ne doivent plus l'être
 *
 *   ['mots', 'courge', 'courge-red-kuri', 'potimarron orange']
 *       cette référence porte ces mots et aucun autre ; une liste vide les retire
 *
 * C'est ce qui rend le journal rejouable sans registre : appliquer deux fois la
 * même ligne ne fait rien la seconde fois, et personne n'a à tenir la liste de ce
 * qui a déjà tourné.
 *
 * Le fichier ne se vide jamais.
 */
class VarietyJournalLib {

	const FILE = __DIR__.'/varietyJournalData.php';

	const REFERENCE = 'reference';
	const GRAPHIE = 'graphie';
	const FUSION = 'fusion';
	const RETRAIT = 'retrait';
	const DETACHEMENT = 'detachement';
	const MOTS = 'mots';

	private static array $cPlantReference = [];

	public static function get(): array {

		return require self::FILE;

	}

	/**
	 * La commande complète pour lancer une route, telle qu'on la tape.
	 *
	 * Les scripts se renvoient les uns aux autres dans leurs messages, et une route
	 * seule ne se copie pas dans un terminal. L'application et l'environnement sont
	 * ceux du passage en cours : ce qui s'affiche est donc la commande qui vaut
	 * ici, et non une forme générique qu'il faudrait adapter — c'est justement en
	 * l'adaptant qu'on se trompe d'environnement.
	 */
	public static function getCommand(string $route, string $arguments = ''): string {

		return 'php framework/lime.php -e '.LIME_ENV.' '.$route.($arguments === '' ? '' : ' '.$arguments);

	}

	/**
	 * L'espèce de référence que désigne un fqn d'espèce du journal.
	 *
	 * Ici plutôt que dans chaque script : les trois qui appliquent le journal ont
	 * besoin de la même résolution, et deux définitions qui divergeraient feraient
	 * qu'une ligne s'applique dans l'un et pas dans l'autre.
	 */
	public static function getPlantReference(string $plantFqn): \reference\Plant {

		// Une requête par ligne de journal, et le fichier ne se vide jamais : sans
		// cache, le coût de la migration croît avec l'historique des décisions alors
		// que les espèces, elles, restent 71. Le référentiel est commun à toutes les
		// structures — ce n'est pas du contenu de tenant —, une mémoïsation simple
		// est donc sans risque ici.
		self::$cPlantReference[$plantFqn] ??= \reference\Plant::model()
			->select(['id', 'fqn', 'name', 'tagsAccepted'])
			->whereFqn($plantFqn)
			->get();

		return self::$cPlantReference[$plantFqn];

	}

	public static function getVarietyReference(\reference\Plant $ePlantReference, string $varietyFqn): \reference\PlantVariety {

		return \reference\PlantVariety::model()
			->select(['id', 'fqn', 'name', 'tags'])
			->wherePlant($ePlantReference)
			->whereFqn($varietyFqn)
			->get();

	}

	/**
	 * La dernière ligne 'mots' de chaque variété : elle dit la liste entière, donc
	 * les précédentes ne comptent plus.
	 */
	public static function getLatestTags(array $journal): array {

		$latest = [];

		foreach($journal as $entry) {

			if($entry[0] === self::MOTS) {
				$latest[$entry[1].' '.$entry[2]] = $entry;
			}

		}

		return $latest;

	}

	/**
	 * Ce qui sépare la base des mots que décrivent ces lignes du journal :
	 *
	 *   cPlantVariety  les variétés à écrire, `tags` portant déjà la liste voulue
	 *   absent         les fqn des variétés que la base n'a pas
	 *   refused        par fqn de variété, les mots que son espèce n'accepte pas
	 *
	 * Un mot refusé ne retient pas les autres mots de sa ligne : ils s'écrivent, et
	 * la variété n'est plus à écrire ensuite. Une variété réunie à une autre ne
	 * reçoit plus de mots, et sa ligne ne la dit pas absente une fois supprimée.
	 */
	public static function getPendingTags(array $journal): array {

		$pending = [
			'cPlantVariety' => new \Collection(),
			'absent' => [],
			'refused' => [],
		];

		$tagsByPlant = [];
		$fusions = array_column(array_filter($journal, fn(array $entry) => $entry[0] === self::FUSION), 3, 2);

		foreach(self::getLatestTags($journal) as [, $plantFqn, $varietyFqn, $value]) {

			if(isset($fusions[$varietyFqn])) {
				continue;
			}

			$ePlantReference = self::getPlantReference($plantFqn);
			$ePlantVariety = $ePlantReference->empty() ? new \reference\PlantVariety() : self::getVarietyReference($ePlantReference, $varietyFqn);

			if($ePlantVariety->empty()) {
				$pending['absent'][] = $varietyFqn;
				continue;
			}

			$tagsByPlant[$plantFqn] ??= self::getTagsAccepted($ePlantReference);

			$words = ($value === '') ? [] : explode(' ', $value);
			$refused = array_values(array_diff($words, array_keys($tagsByPlant[$plantFqn])));

			if($refused !== []) {
				$pending['refused'][$varietyFqn] = $refused;
			}

			$tags = array_values(array_intersect_key($tagsByPlant[$plantFqn], array_flip($words)));

			if($tags !== $ePlantVariety['tags']) {
				$ePlantVariety['tags'] = $tags;
				$pending['cPlantVariety'][$ePlantVariety['id']] = $ePlantVariety;
			}

		}

		return $pending;

	}

	/**
	 * Porte en base les mots que décrivent ces lignes, et rend ce qui l'en séparait.
	 *
	 * Sans `build()` : ces mots viennent du journal arbitré, pas d'une saisie, et
	 * `getPendingTags()` a écarté ceux que l'espèce n'accepte pas.
	 */
	public static function applyTags(array $journal, bool $write): array {

		$pending = self::getPendingTags($journal);

		if($write) {

			foreach($pending['cPlantVariety'] as $ePlantVariety) {
				\reference\PlantVarietyLib::update($ePlantVariety, ['tags']);
			}

		}

		return $pending;

	}

	/**
	 * Les mots qu'une espèce accepte, `[fqn => id]`, dans l'ordre de `tagsAccepted`,
	 * du plus structurant au plus anecdotique.
	 */
	private static function getTagsAccepted(\reference\Plant $ePlantReference): array {

		if($ePlantReference['tagsAccepted'] === []) {
			return [];
		}

		$cPlantTag = \reference\PlantTag::model()
			->select(['id', 'fqn'])
			->whereId('IN', $ePlantReference['tagsAccepted'])
			->getCollection(index: 'id');

		$tags = [];

		foreach($ePlantReference['tagsAccepted'] as $tag) {

			if($cPlantTag->offsetExists($tag)) {
				$tags[$cPlantTag[$tag]['fqn']] = $tag;
			}

		}

		return $tags;

	}

	/**
	 * Ajoute des lignes à la suite, sans jamais toucher aux précédentes.
	 *
	 * Les doublons exacts sont écartés : une décision reprise à l'identique lors
	 * d'une seconde revue n'a pas à figurer deux fois. Deux lignes qui portent sur
	 * la même cible sans être identiques restent toutes les deux — c'est un
	 * changement d'avis, et l'ordre dit lequel gagne.
	 *
	 * Une ligne 'mots' se compare à la dernière de sa variété seulement : revenir à
	 * une liste d'avant est un nouvel avis, qui doit passer après celui qu'il
	 * remplace.
	 */
	public static function append(array $entries): int {

		if($entries === []) {
			return 0;
		}

		$journal = self::get();
		$added = self::getAdded($journal, $entries);

		if($added === []) {
			return 0;
		}

		self::write(array_merge($journal, $added));

		return count($added);

	}

	/**
	 * Parmi ces lignes, celles que le journal ne porte pas encore.
	 */
	public static function getAdded(array $journal, array $entries): array {

		$known = [];

		foreach($journal as $entry) {
			$known[implode("\0", $entry)] = TRUE;
		}

		$tagsLatest = self::getLatestTags($journal);
		$added = [];

		foreach($entries as $entry) {

			if($entry[0] === self::MOTS) {

				$variety = $entry[1].' '.$entry[2];

				if(($tagsLatest[$variety] ?? NULL) !== $entry) {
					$tagsLatest[$variety] = $entry;
					$added[] = $entry;
				}

				continue;

			}

			$key = implode("\0", $entry);

			if(isset($known[$key])) {
				continue;
			}

			$known[$key] = TRUE;
			$added[] = $entry;

		}

		return $added;

	}

	/**
	 * Retire du journal toutes les lignes qui portent sur une référence, et rend
	 * leur nombre.
	 *
	 * Le journal ne s'efface pas d'ordinaire — une décision appliquée ailleurs ne se
	 * reprend pas en la faisant disparaître. Mais l'arbitrage se fait sur un seul
	 * environnement, et le journal n'en part qu'une fois commité : tant qu'il n'a
	 * pas voyagé, se raviser doit pouvoir effacer, sinon la revue laisse derrière
	 * elle l'ordre de créer ce qu'on vient d'écarter.
	 *
	 * L'appelant vérifie que la référence n'est pas déjà en base avant d'appeler :
	 * si elle y est, d'autres environnements l'ont peut-être reçue, et effacer ne
	 * les corrigerait pas.
	 */
	public static function removeReference(string $plantFqn, string $varietyFqn): int {

		$journal = self::get();

		$reste = array_values(array_filter(
			$journal,
			fn($entry) => ($entry[1] !== $plantFqn or $entry[2] !== $varietyFqn)
		));

		$retires = count($journal) - count($reste);

		if($retires > 0) {
			self::write($reste);
		}

		return $retires;

	}

	/**
	 * Remet le journal à zéro, en-tête compris.
	 *
	 * Réservé à plant/configure/variety/journalPurge, qui ne l'appelle qu'après
	 * avoir vérifié que la base porte chaque ligne. Vider sans cette garde ferait
	 * disparaître des décisions que d'autres environnements n'ont pas reçues.
	 */
	public static function purge(): void {

		self::write([]);

	}

	private static function write(array $journal): void {

		$h = self::getHeader();
		$h .= "return [\n\n";

		// Les colonnes sont alignées sur la ligne la plus large, pas sur une valeur
		// fixe : c'est ce qui rend le fichier lisible en diagonale, et l'alignement ne
		// se recalcule que sur ce que le fichier contient déjà.
		$widths = [0, 0, 0];

		foreach($journal as $entry) {

			foreach([0, 1, 2] as $column) {
				$widths[$column] = max($widths[$column], mb_strlen(var_export($entry[$column], TRUE)));
			}

		}

		foreach($journal as $entry) {

			$h .= "\t[";

			foreach([0, 1, 2] as $column) {
				$h .= mb_str_pad(var_export($entry[$column], TRUE).',', $widths[$column] + 2);
			}

			$h .= var_export($entry[3], TRUE)."],\n";

		}

		file_put_contents(self::FILE, $h."\n];\n");

	}

	private static function getHeader(): string {

		$h = "<?php\n";
		$h .= "/**\n";
		$h .= " * Les décisions prises sur le référentiel de variétés, une ligne chacune.\n";
		$h .= " *\n";
		$h .= " * Écrit par plant/configure/variety/arbitrage, appliqué par\n";
		$h .= " * variety/referenceEnrich puis variety/nameEnrich. Ne se vide jamais :\n";
		$h .= " * c'est lui qui porte une décision d'un environnement à l'autre.\n";
		$h .= " *\n";
		$h .= " * Chaque ligne décrit un état voulu, pas un geste, et se rejoue donc sans\n";
		$h .= " * effet :\n";
		$h .= " *\n";
		$h .= " *   reference  <espèce> <fqn>              <nom retenu>\n";
		$h .= " *   graphie    <espèce> <fqn>              <nom saisi qui lui revient>\n";
		$h .= " *   fusion     <espèce> <fqn abandonné>    <fqn qui le remplace>\n";
		$h .= " *   retrait    <espèce> <fqn>              <nom saisi qui ne lui revient plus>\n";
		$h .= " *   detachement <espèce> <fqn>             <nom saisi à ne plus rattacher>\n";
		$h .= " *   mots       <espèce> <fqn>              <tous ses mots, séparés par une espace>\n";
		$h .= " */\n";

		return $h;

	}

}
?>
