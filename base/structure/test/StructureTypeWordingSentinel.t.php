<?php
namespace structure;

/**
 * Test-sentinelle : un texte d'un écran de groupe nomme le groupe par `getText()` de son type.
 *
 * Le vocabulaire d'un groupe dépend de son type : « le groupe » pour une communauté ou une
 * formation, « le réseau », « le groupement de producteurs ». Un texte de `base/structure/ui` qui
 * écrit l'un de ces noms en dur le dit à tous les types qui passent par l'écran, et un réseau lit
 * alors « groupe ». `.claude/lexique/groupes.md` le constate : un mot refusé borné à un chemin ne
 * sait pas dire le type, donc la règle des mots refusés de `WritingSentinel` ne peut pas tenir ce
 * vocabulaire, et c'est cette sentinelle qui le tient.
 *
 * Les noms ne sont pas recopiés : ils se lisent dans la valeur `'the'` de `getText()` des quatre
 * types de groupe, article retiré, au singulier et au pluriel. Un type qui change son nom change ce
 * que la règle cherche, sans toucher ce fichier.
 *
 * Un texte est relevé quand il est un argument traduit de `s()` ou `p()` dans un `.u.php` de
 * `base/structure/ui`, hors des méthodes `getText()`, qui sont précisément l'endroit où le nom
 * s'écrit. L'existant est déclaré fichier par fichier, en nombre : il ne peut que baisser.
 *
 * Une seconde règle tient les écrans qui n'existent que pour un réseau (`NETWORK_ONLY`) : « groupe » n'y est
 * jamais écrit seul. L'ensemble est « le réseau », une de ses parties « le sous-groupe » (décidé le 2026-12-23), et
 * aucun `getText()` n'est en cause, ces écrans n'ayant qu'un type. Zéro toléré.
 *
 * Ce qu'elle ne voit pas, et qui reste à la relecture :
 * - les rôles (« administrateur », « membre », « formateur ») : leur nom dépend aussi du type, mais
 *   aucune méthode n'en porte la liste par type à laquelle comparer, et « administrateur » reste
 *   juste sur la page d'administration d'une ferme ;
 * - un texte qui nomme bien le groupe par `getText()` mais emploie un mot de groupe ailleurs dans
 *   la même phrase est relevé comme les autres : le nombre déclaré compte des chaînes, pas des
 *   fautes ;
 * - un nom de groupe écrit hors de `base/structure/ui` (un mail, un écran de `learning`).
 *
 * Lancement : dev/test package=structure file=StructureTypeWordingSentinel
 */
class StructureTypeWordingSentinelTest extends \dev\SentinelTest {

	/**
	 * Les types de groupe dont le nom se lit dans `getText()`.
	 */
	const TYPES = [
		'base/structure/ui/StructureCommunity.u.php',
		'base/structure/ui/StructureEducation.u.php',
		'base/structure/ui/StructureNetwork.u.php',
		'base/structure/ui/StructureShop.u.php',
	];

	/**
	 * Les écrans qu'un réseau est seul à lire. Les essais n'y sont pas : ils nomment aussi un groupe de formation.
	 */
	const NETWORK_ONLY = [
		'base/structure/ui/StructureNetwork.u.php',
		'commercialisation/quotation/ui/',
	];

	/** « groupe » écrit seul, hors de « sous-groupe » */
	const GROUP = '/(?<!\p{L})(?<!sous-)groupes?(?!\p{L})/iu';

	/**
	 * Mesuré le 2026-10-01, identique sur origin/main, puis baissé le 2026-10-12 : la mise en route
	 * et la création d'un réseau disent « réseau » (lots MR3b et MR4 du chantier e-learning, le
	 * second pour le titre du bandeau de fin). Une partie est
	 * juste et y restera : un texte propre à un type (`StructureShop`), ou un écran de création où le
	 * type n'est pas encore choisi. Le questionnaire des producteurs parle des réseaux de la FNAB
	 * (GAB, GRAB, FRAB) dont le producteur est membre, et non des groupes du produit (décidé le 2026-10-29).
	 * Baissé le 2026-11-14 : l'écran des fermes qu'une personne partage avec un groupe le nomme par
	 * `getText()` (lot G134 du chantier groupe).
	 * Monté le 2026-11-20 : le filtre « Réseaux » de l'administration des structures nomme le type
	 * qu'il choisit, un texte propre à un type (lot G158b du chantier groupe).
	 * Monté le 2026-11-21 : l'accueil d'un conseiller sans structure lui propose de créer un réseau
	 * d'accompagnement, le groupe de producteurs ne se créant plus ; le type n'existe pas encore,
	 * aucun `getText()` ne le nomme (lot G159a du chantier groupe).
	 * Monté le 2026-11-21 : le paramétrage d'une structure titre « Groupes » la liste de ses
	 * rattachements, qui mêle les types ; chaque carte nomme le sien par `getText()`.
	 * Déplacé le 2026-11-22 : l'affiche du formulaire de création d'un groupe de formation passe de
	 * `StructureCommunityUi` à `StructureEducationUi`, la classe de son type, un texte propre à un
	 * type (lot G159b du chantier groupe).
	 * Baissé le 2026-11-23 : le libellé de la couleur du groupe quitte `CommunityUi` avec la colonne
	 * (lot G159c du chantier groupe).
	 * Monté le 2026-12-02 : le réglage de l'adresse de contact dans les e-mails aux inscrits nomme le
	 * réseau, seul type qui date ses formations et ouvre ses réglages d'inscription (`isNetwork` sur
	 * `learning/community:updateEnrollment`), un texte propre à un type.
	 * Baissé le 2026-12-19 : la reprise des textes de structure nomme le groupe par `getText()` dans
	 * des refus d'Alert, l'invitation et les écrans des fermes d'un groupe.
	 * Baissé le 2026-12-23 : « réseau » pour l'ensemble et « sous-groupe » pour une partie. Les refus reçoivent leur
	 * structure et la nomment par `getText()`, les succès n'en nomment plus.
	 * Monté le 2026-12-23 : `Structure.u.php` titre une liste qui mêle des réseaux et des groupes
	 * (`getCommunitiesText()`), aucun type ne nommant les deux.
	 * Monté le 2026-12-24 : l'invitation d'un réseau a son écran, ses refus et ses succès (`InviteUi::getNetwork()`,
	 * `getPendingNetwork()`), et une ferme, une AMAP ou une formation gardent les leurs. Chaque texte est dans une branche
	 * réservée à un réseau (`Structure::isNetwork()`, `Invite::isNetworkMember()`), un texte propre à un type.
	 * Monté le 2026-12-24 : `StructureNetwork.u.php`, la classe d'un seul type, porte le partage d'une ferme avec un réseau.
	 * Monté le 2026-12-24 : inviter des membres dans un réseau ajoute deux refus, une adresse déjà membre et un réseau
	 * fermé, chacun dans une branche réservée à un réseau.
	 * `Invite.u.php` remonte à 11 avec la phrase du lien d'invitation (« Toute personne qui l'ouvre peut rejoindre le
	 * réseau »).
	 * Monté le 2026-12-25 : l'équipe d'un réseau lit les ateliers de ses fermes (décidé le 2026-12-24). `getProfileAudience()` le dit à
	 * la ferme dont le profil est fermé, pour tous ses réseaux à la fois, et `StructureNetwork.u.php` à qui partage la sienne.
	 * Monté le 2026-12-10 : les mots de recherche de Clients disent « groupe de clients », un groupe de
	 * la vente et non un type de structure (lot 6-mots-cles du chantier aide-navigation).
	 */
	const DECLARED = [
		'base/structure/ui/Admin.u.php' => 1,
		'base/structure/ui/Alert.u.php' => 11,
		'base/structure/ui/Community.u.php' => 2,
		'base/structure/ui/CommunityStart.u.php' => 1,
		'base/structure/ui/Invite.u.php' => 11,
		'base/structure/ui/Member.u.php' => 4,
		'base/structure/ui/MenuSearch.u.php' => 1,
		'base/structure/ui/Notification.u.php' => 2,
		'base/structure/ui/ProducerSurvey.u.php' => 1,
		'base/structure/ui/Structure.u.php' => 13,
		'base/structure/ui/StructureCommunity.u.php' => 1,
		'base/structure/ui/StructureEducation.u.php' => 2,
		'base/structure/ui/StructureNetwork.u.php' => 7,
		'base/structure/ui/StructureShop.u.php' => 3,
	];

	private array $nouns = [];

	public function init() {

		$files = \dev\SentinelLib::getFiles('.u.php');

		foreach(self::TYPES as $file) {
			array_push($this->nouns, ...self::findNouns(\dev\SentinelLib::getTokens(file_get_contents($files[$file]))));
		}

		$this->nouns = array_values(array_unique($this->nouns));
		$patterns = array_map(self::getPattern(...), $this->nouns);

		foreach($files as $file => $path) {

			if(array_any(self::NETWORK_ONLY, fn(string $prefix) => str_starts_with($file, $prefix))) {
				$this->addFound('groupInNetwork', $file, self::findGroup(\dev\SentinelLib::getTokens(file_get_contents($path))));
			}

			if(str_starts_with($file, 'base/structure/ui/') === FALSE) {
				continue;
			}

			$this->addFound('typeWording', $file, self::findHardcoded(\dev\SentinelLib::getTokens(file_get_contents($path)), $patterns));

		}

	}

	/**
	 * Le nom que porte la valeur `'the'` de `getText()`, sans son article.
	 *
	 * @return string[]
	 */
	private static function findNouns(array $tokens): array {

		$nouns = [];

		foreach($tokens as $i => $token) {

			if(
				$token[0] === T_CONSTANT_ENCAPSED_STRING and
				$token[1] === '\'the\'' and
				($tokens[$i + 1][0] ?? NULL) === T_DOUBLE_ARROW and
				in_array($tokens[$i + 2][1] ?? NULL, ['s', 'p'], TRUE) and
				($tokens[$i + 4][0] ?? NULL) === T_CONSTANT_ENCAPSED_STRING
			) {
				$nouns[] = preg_replace('/^(le |la |les |l\')/u', '', self::getString($tokens[$i + 4]));
			}

		}

		return $nouns;

	}

	/**
	 * Le premier mot prend la marque du pluriel : « réseaux », « groupements de producteurs ».
	 */
	private static function getPattern(string $noun): string {

		$words = explode(' ', preg_quote($noun, '/'), 2);
		$words[0] .= '[sx]?';

		return '/(?<!\p{L})'.implode(' ', $words).'(?!\p{L})/iu';

	}

	/**
	 * @return int[]
	 */
	private static function findHardcoded(array $tokens, array $patterns): array {

		$excluded = [];

		foreach($tokens as $i => $token) {

			if(
				$token[0] === T_FUNCTION and
				($tokens[$i + 1][1] ?? NULL) === 'getText'
			) {

				$j = $i;

				while(in_array($tokens[$j][0], ['{', ';'], TRUE) === FALSE) {
					$j++;
				}

				if($tokens[$j][0] === '{') {
					$excluded[] = [$tokens[$j][2], $tokens[\dev\SentinelLib::getClosing($tokens, $j)][2]];
				}

			}

		}

		$lines = [];

		foreach(self::findTexts($tokens) as [$line, $text]) {

			foreach($excluded as [$from, $to]) {

				if($line >= $from and $line <= $to) {
					continue 2;
				}

			}

			foreach($patterns as $pattern) {

				if(preg_match($pattern, $text) === 1) {
					$lines[] = $line;
					break;
				}

			}

		}

		return $lines;

	}

	/**
	 * @return int[]
	 */
	private static function findGroup(array $tokens): array {
		return array_column(array_filter(self::findTexts($tokens), fn(array $text) => preg_match(self::GROUP, $text[1]) === 1), 0);
	}

	public function testDetectors(): void {

		$this->assertEquals(['groupe', 'réseau', 'groupement de producteurs'], $this->nouns, 'noms lus dans getText()');

		$patterns = array_map(self::getPattern(...), ['réseau', 'groupement de producteurs']);

		$tokens = \dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			class X {
				public static function getText(Structure $e, string $text): string {
					return match($text) {
						'the' => s("le réseau"),
					};
				}
				public function a(Structure $e): string {
					// Le réseau ne paraît pas ici
					return s("Rejoindre {the}", ['the' => static::getText($e, 'the')]).s("Les réseaux de la région")
						.p("Un groupement de producteurs", "{value} groupements de producteurs", 2)
						.s("Le réseautage").'Le réseau';
				}
			}
			PHP);

		$this->assertEquals([10, 11, 11], self::findHardcoded($tokens, $patterns), 'findHardcoded');

		$tokens = \dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			class X {
				public function a(): string {
					return s("Les sous-groupes du réseau").s("Sous-groupe")
						.s("Retirer du groupe")
						.p("Un groupe", "{value} groupes", 2)
						.s("Le groupement et le regroupement").'le groupe';
				}
			}
			PHP);

		$this->assertEquals([5, 6, 6], self::findGroup($tokens), 'findGroup');

		// La même lecture trouve « groupe » là où il est juste : la formation, qui se nomme ainsi
		$files = \dev\SentinelLib::getFiles('.u.php');
		$this->assertTrue(self::findGroup(\dev\SentinelLib::getTokens(file_get_contents($files['base/structure/ui/StructureEducation.u.php']))) !== [], 'le groupe de formation se nomme « groupe »');

	}

	/**
	 * Un texte que `StructureNetworkUi` ne redéfinit pas lui vient de la classe commune, où « groupe » est juste : chaque
	 * clé des deux classes se lit telle qu'un réseau la reçoit.
	 */
	public function testNoGroupInheritedByNetwork(): void {

		$files = \dev\SentinelLib::getFiles('.u.php');
		$keys = [];

		foreach(['base/structure/ui/StructureCommunity.u.php', 'base/structure/ui/StructureNetwork.u.php'] as $file) {
			// Une clé qu'un type refuse (`throw`) n'a pas de texte à lire
			preg_match_all("/^\t\t\t'(\w+)' => (?!throw)/m", file_get_contents($files[$file]), $matches);
			$keys = [...$keys, ...$matches[1]];
		}

		$this->assertTrue(count($keys) > 100, 'les clés des deux classes se lisent');

		$eStructure = new Structure(['type' => Structure::COMMUNITY, 'communityType' => Structure::NETWORK]);
		$found = [];

		foreach(array_unique($keys) as $key) {
			foreach([1, 2] as $value) {
				if(preg_match(self::GROUP, StructureUi::getText($eStructure, $key, $value)) === 1) {
					$found[] = $key;
				}
			}
		}

		$this->assertEquals([], array_unique($found), 'texte hérité à redéfinir dans StructureNetworkUi::getText()');

	}

	public function testGroupInNetwork(): void {
		$this->assertRatchet('groupInNetwork', [], '« groupe » écrit seul dans un écran de réseau : « réseau » pour l\'ensemble, « sous-groupe » pour une de ses parties');
	}

	public function testTypeWording(): void {
		$this->assertRatchet('typeWording', self::DECLARED, 'nom de groupe écrit en dur dans un texte de base/structure/ui : le dire par {the} et StructureUi::getText($eStructure, \'the\'), qui donne le nom propre au type');
	}

}
?>
