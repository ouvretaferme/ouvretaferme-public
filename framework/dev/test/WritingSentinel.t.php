<?php
namespace dev;

/**
 * Règles de la section « Rédaction » du CLAUDE.md.
 *
 * « ferme » n'a pas de sentinelle : ses exceptions (la production, la mercuriale) se lisent dans
 * le sens du texte, pas dans son emplacement.
 *
 * Les règles sur les mots ne lisent que le texte d'interface : les arguments de `s()` et `p()` en
 * PHP, les chaînes à guillemets doubles et les gabarits des JS de package. Jamais les commentaires,
 * ni l'apostrophe en JS, qui y délimite des sélecteurs et des clés, ni les tests, dont les chaînes
 * plantent la forme fautive pour l'éprouver.
 *
 * Il n'y a aucune liste transverse de mots interdits : « porter » reste juste dans « la livraison
 * porte deux modes ». Ce qui se refuse est un verbe du modèle dont le sujet est un objet, une forme
 * redressée en relecture (la liste ne s'allonge qu'à un redressement, jamais d'avance), dont
 * « Veuillez », redressé le 2026-10-16 au profit de l'impératif (« Choisissez une date »), et un mot
 * refusé par le lexique de son domaine (`.claude/lexique/*.md`), borné à la portée de sa ligne.
 *
 * Lancement : dev/test package=dev file=WritingSentinel
 */
class WritingSentinelTest extends SentinelTest {

	/**
	 * Un verbe du modèle employé pour un objet. Les objets nommés sont ceux que les retours ont vus
	 * sujets de « porter » ; « naît », « désigner » et « doit porter » sont relevés tels qu'ils
	 * ont été renvoyés.
	 */
	const OBJECT_VERB_PATTERNS = [
		'/(?<!\p{L})(compte|fiche|écriture|ligne|case)s?(?!\p{L})[^.!?;:]{0,40}?(?<!\p{L})(ne |n\')?port(e|es|ent|ait|aient|era|eront)(?!\p{L})/iu',
		'/(?<!\p{L})naît(?!\p{L})/iu',
		'/(?<!\p{L})désigner(?!\p{L})/iu',
		'/(?<!\p{L})doi(t|vent) porter(?!\p{L})/iu',
	];

	/**
	 * Les formes redressées en relecture : « de même rang » pour une planche (2026-09-27), « passer
	 * sur » une offre.
	 */
	const REDRESSED_PATTERNS = [
		'/(?<!\p{L})de même rang(?!\p{L})/iu',
		'/(?<!\p{L})pass(e|es|er|ent|é|ée|és|ées)\s+sur\s+(une|l\'|la|les|cette|chaque)\s*offres?(?!\p{L})/iu',
	];

	/**
	 * Une forme redressée, tenue hors de REDRESSED parce que sa dette se compte par
	 * centaines quand l'autre se compte à l'unité : dans un même cliquet, un « de même rang » corrigé
	 * s'échangerait contre un « Veuillez » neuf sans que le compte d'un fichier bouge. La minuscule
	 * compte : « Aucun fichier n'a été reçu, veuillez sélectionner un fichier » se redresse comme la
	 * phrase qui l'ouvre.
	 */
	const VEUILLEZ_PATTERNS = [
		'/(?<!\p{L})veuillez(?!\p{L})/iu',
	];

	/**
	 * Une forme pronominale à sens passif, « le produit se vend », « la fiche s'ouvre » : le texte dit
	 * qui fait le geste, « vous vendez ce produit », ou ce que l'utilisateur voit, « le produit est en
	 * vente » (décidé le 2026-11-19). Le passé composé et l'infinitif comptent (« s'est réparti »,
	 * « peut se vendre ») ; « s'il » et « s'y » seuls ne sont pas un verbe.
	 */
	const PRONOMINAL_PATTERN = '/(?<!\p{L})s(?:e\s+|[\'’])(?:(?:y|en)\s+)?(?:(?:est|sont|était|étaient|sera|seront)\s+)?(?!(?:il|ils|y|en|est|sont|était|étaient|sera|seront)(?!\p{L}))(\p{L}+)/iu';

	/**
	 * Les verbes dont la forme pronominale n'est pas un passif : une personne agit sur elle-même
	 * (« s'inscrire », « se connecter »), ou le verbe n'existe qu'ainsi (« il s'agit », « s'occuper »,
	 * « une erreur s'est produite », « se former », « s'adresser à », « s'appuyer sur »). Lus sur le début
	 * du mot, pour couvrir chaque conjugaison, sauf « former », borné à ses formes pour laisser
	 * passer « se formatent ».
	 */
	const PRONOMINAL_ALLOWED = '/^(inscri|réinscri|désinscri|connect|déconnect|reconnect|abonn|réabonn|désabonn|souv[ie]n|tromp|rend|identifi|authentifi|agi|occup|souci|produi|form(?:e|es|ent|er|ait|aient)$|adress|appui|appuy)/iu';

	const OBJECT_VERB = [
		'accounting/asset/ui/Csv.u.php' => 1,
		'accounting/asset/ui/Register.u.php' => 1,
		'accounting/financialYear/ui/Dev.o.php' => 1,
		'accounting/financialYear/ui/FinancialYear.u.php' => 3,
		'accounting/invoicing/ui/BusinessRule.u.php' => 1,
		'accounting/taxReturn/ui/Control.u.php' => 1,
		'commercialisation/amap/ui/Subscription.u.php' => 1,
		'commercialisation/selling/ui/Customer.u.php' => 1,
		'main/admin/ui/Statistic.u.php' => 2,
		'main/design/ui/Design.u.php' => 2,
		'main/design/ui/Pdf.u.php' => 1,
	];

	const REDRESSED = [
		'main/subscription/ui/Mail.u.php' => 1,
	];

	const LEXICON = [
		// La clôture de l'exercice (Cash.u.php) garde son nom :
		// le refus de « clôturer » ne vaut que pour le cahier de caisse et ses mois (.claude/lexique/comptabilite.md).
		'accounting/cash/ui/Cash.u.php' => 2,
		'accounting/cash/ui/Dev.o.php' => 2,
	];

	const VEUILLEZ = [
		'accounting/asset/ui/Alert.u.php' => 1,
		'accounting/bank/ui/Alert.u.php' => 24,
		'accounting/cash/ui/Alert.u.php' => 2,
		'accounting/company/ui/Alert.u.php' => 1,
		'accounting/financialYear/ui/Alert.u.php' => 3,
		'accounting/help/ui/Alert.u.php' => 1,
		'accounting/invoicing/ui/Alert.u.php' => 3,
		'accounting/invoicing/ui/Event.u.php' => 1,
		'connector/pdp/ui/Address.u.php' => 1,
		'connector/pdp/ui/Alert.u.php' => 6,
		'connector/stripe/ui/Alert.u.php' => 1,
		'connector/sumup/ui/ReaderCheckout.u.php' => 3,
		'accounting/thirdParty/ui/Alert.u.php' => 2,
		// Généré au démarrage depuis AlertUi::getJavascript() : se redresse dans base/media/ui/Alert.u.php.
		'base/media/static/js/conf.js' => 4,
		'base/media/ui/Alert.u.php' => 4,
		'base/structure/ui/Invite.u.php' => 1,
		'base/user/ui/Alert.u.php' => 15,
		'commercialisation/payment/ui/Alert.u.php' => 4,
		'base/product/ui/Alert.u.php' => 9,
		'commercialisation/selling/ui/Alert.u.php' => 16,
		'commercialisation/shop/ui/Alert.u.php' => 5,
		'commercialisation/shop/ui/Basket.u.php' => 6,
		'commercialisation/shop/ui/Date.u.php' => 1,
		'commercialisation/shop/view/public.v.php' => 1,
		'framework/api/ui/Alert.u.php' => 4,
		'framework/dev/ui/Alert.u.php' => 1,
		'framework/editor/ui/Editor.u.php' => 2,
		'main/analyze/ui/Alert.u.php' => 3,
		'main/subscription/ui/Alert.u.php' => 1,
		'main/website/ui/Alert.u.php' => 1,
		'production/map/ui/Alert.u.php' => 10,
		'crop/sequence/ui/Alert.u.php' => 1,
	];

	const PRONOMINAL = [
		'accounting/asset/ui/Csv.u.php' => 4,
		'accounting/asset/ui/Depreciation.u.php' => 1,
		'accounting/cash/ui/Alert.u.php' => 2,
		'accounting/cash/ui/Cash.u.php' => 4,
		'accounting/company/ui/Alert.u.php' => 1,
		'accounting/financialYear/ui/Alert.u.php' => 5,
		'accounting/financialYear/ui/Fec.u.php' => 1,
		'accounting/financialYear/ui/FinancialYear.u.php' => 9,
		'accounting/financialYear/ui/Import.u.php' => 2,
		'accounting/invoicing/ui/BusinessRule.u.php' => 2,
		'accounting/invoicing/view/reporting.v.php' => 2,
		'accounting/journal/ui/Alert.u.php' => 1,
		'accounting/loan/ui/Reading.u.php' => 1,
		'accounting/overview/ui/AncillaryResult.u.php' => 1,
		'accounting/overview/ui/Threshold.u.php' => 7,
		'accounting/projection/ui/Projection.u.php' => 1,
		'accounting/taxReturn/ui/Control.u.php' => 2,
		'accounting/taxReturn/ui/Form2033.u.php' => 1,
		'accounting/taxReturn/ui/Form2033Control.u.php' => 4,
		'accounting/taxReturn/ui/Form2143.u.php' => 1,
		'accounting/taxReturn/ui/Line.u.php' => 1,
		'accounting/taxReturn/ui/Result.u.php' => 1,
		'accounting/thirdParty/ui/Alert.u.php' => 1,
		'accounting/thirdParty/ui/Csv.u.php' => 3,
		'accounting/town/ui/Town.u.php' => 5,
		'accounting/training/ui/Alert.u.php' => 31,
		'accounting/training/ui/Farm.u.php' => 1,
		'base/block/ui/BlockType.u.php' => 1,
		'base/entry/ui/Entry.u.php' => 7,
		'base/hr/ui/Dev.o.php' => 1,
		'base/mail/ui/Contact.u.php' => 1,
		'base/mail/ui/Main.o.php' => 1,
		'base/note/ui/Dev.o.php' => 2,
		'base/product/ui/Category.u.php' => 1,
		'base/product/ui/Configuration.u.php' => 1,
		'base/product/ui/Dev.o.php' => 1,
		'base/product/ui/Variant.u.php' => 2,
		'base/sandbox/ui/Alert.u.php' => 1,
		'base/sandbox/ui/Design.o.php' => 13,
		'base/scene/model/paysan-a.js' => 1,
		'base/scene/static/js/building.js' => 1,
		'base/structure/ui/Member.u.php' => 1,
		'base/structure/ui/Role.u.php' => 1,
		'base/structure/ui/Tip.u.php' => 2,
		'base/user/ui/Tab.u.php' => 1,
		'commercialisation/amap/ui/Csv.u.php' => 1,
		'commercialisation/amap/ui/Mail.u.php' => 5,
		'commercialisation/amap/ui/Membership.u.php' => 1,
		'commercialisation/amap/ui/SubscriptionRequest.u.php' => 1,
		'commercialisation/catalog/ui/Alert.u.php' => 1,
		'commercialisation/external/ui/Document.u.php' => 2,
		'commercialisation/external/ui/Line.u.php' => 1,
		'commercialisation/local/ui/Amap.u.php' => 1,
		'commercialisation/payment/ui/Method.u.php' => 1,
		'connector/edi/ui/Alert.u.php' => 1,
		'connector/edi/ui/VatSend.u.php' => 1,
		'connector/sumup/ui/Sumup.u.php' => 2,
		'commercialisation/quotation/ui/Alert.u.php' => 1,
		'commercialisation/quotation/ui/Community.u.php' => 2,
		'commercialisation/quotation/ui/Suggestion.u.php' => 1,
		'commercialisation/selling/ui/Archive.u.php' => 1,
		'commercialisation/selling/ui/Csv.u.php' => 1,
		'commercialisation/selling/ui/Customer.u.php' => 1,
		'commercialisation/selling/ui/CustomerMerge.u.php' => 1,
		'commercialisation/selling/ui/Dev.o.php' => 2,
		'commercialisation/selling/ui/ExternalRegister.u.php' => 1,
		'commercialisation/selling/ui/Invoice.u.php' => 1,
		'commercialisation/selling/ui/Sale.u.php' => 1,
		'commercialisation/selling/ui/SaleIntention.u.php' => 1,
		'commercialisation/shop/ui/Date.u.php' => 1,
		'commercialisation/shop/ui/Point.u.php' => 4,
		'commercialisation/shop/ui/Shop.u.php' => 3,
		'framework/api/ui/Alert.u.php' => 2,
		'framework/api/ui/ClientRequest.u.php' => 3,
		'framework/api/ui/Oauth.u.php' => 13,
		'framework/editor/ui/Editor.u.php' => 1,
		'main/admin/ui/Statistic.u.php' => 12,
		'main/design/ui/Decor.u.php' => 1,
		'main/design/ui/Design.u.php' => 594,
		'main/design/ui/Dev.u.php' => 14,
		'main/design/ui/Juiciness.u.php' => 26,
		'main/design/ui/Pdf.u.php' => 11,
		'main/design/ui/ThemeToken.u.php' => 2,
		'main/learning/ui/Alert.u.php' => 2,
		'main/learning/ui/Course.u.php' => 3,
		'main/learning/ui/DateEnrollment.u.php' => 13,
		'main/learning/ui/DatePublic.u.php' => 1,
		'main/learning/ui/Dev.o.php' => 3,
		'main/learning/ui/Faq.u.php' => 2,
		'main/partner/ui/SumupCommission.u.php' => 1,
		'main/presentation/ui/AccountingImport.u.php' => 1,
		'main/presentation/ui/Landing.u.php' => 2,
		'main/presentation/ui/Legal.u.php' => 3,
		'main/presentation/ui/Newsletter.u.php' => 1,
		'main/presentation/ui/Restitution.u.php' => 1,
		'main/presentation/ui/RestitutionRequest.u.php' => 1,
		'main/presentation/view/index.v.php' => 1,
		'main/subscription/ui/Design.o.php' => 4,
		'main/subscription/ui/Discord.u.php' => 1,
		'main/subscription/ui/Mail.u.php' => 9,
		'main/subscription/ui/Page.u.php' => 1,
		'main/subscription/ui/Subscription.u.php' => 2,
		'main/website/ui/Manage.u.php' => 1,
		'production/aid/ui/Dev.o.php' => 1,
		'production/aid/ui/Tag.u.php' => 3,
		'production/map/static/js/scene.js' => 2,
		'production/map/ui/Alert.u.php' => 4,
		'production/map/ui/Onboarding.u.php' => 1,
		'production/map/ui/Plan.u.php' => 1,
		'production/map/ui/Plot.u.php' => 2,
		'production/map/ui/Scene.u.php' => 3,
		'crop/series/ui/Cultivation.u.php' => 1, // « ce qui s'y trouve », décidé le 2026-11-29 : « se trouver » n'a pas de sens passif
		'crop/series/ui/Series.u.php' => 1,
		'crop/series/ui/VegetableDashboard.u.php' => 1,
		'production/toolbox/ui/Dev.o.php' => 1,
	];

	/**
	 * Les textes d'interface de chaque fichier, relevés une fois pour les règles sur les mots.
	 * @var array<string, array<int, array{0: int, 1: string}>>
	 */
	private array $texts = [];

	private int $lexiconRows = 0;

	const EM_DASH = [
		'main/design/ui/Design.u.php' => 2,
	];

	public function init() {

		foreach($this->getPhpTokens() as $file => $tokens) {

			$this->addFound('brandElision', $file, $this->findBrandElision($tokens));
			$this->addFound('emDash', $file, $this->findEmDash($tokens));

			if(str_ends_with($file, '.t.php') === FALSE) {
				$this->texts[$file] = self::findTexts($tokens);
			}

		}

		foreach(SentinelLib::getFiles('.js') as $file => $path) {

			$code = file_get_contents($path);

			foreach(explode("\n", $code) as $position => $line) {

				if(preg_match('/d\\\\?[\'’]Ouvretaferme/iu', $line) === 1) {
					$this->addFound('brandElision', $file, [$position + 1]);
				}

			}

			if(str_starts_with($file, 'framework/') === FALSE) {
				$this->texts[$file] = $this->findJsTexts($code);
			}

		}

		$lexicon = $this->getLexicon();

		foreach($this->texts as $file => $texts) {

			$this->addFound('objectVerb', $file, $this->match($texts, self::OBJECT_VERB_PATTERNS));
			$this->addFound('redressed', $file, $this->match($texts, self::REDRESSED_PATTERNS));
			$this->addFound('veuillez', $file, $this->match($texts, self::VEUILLEZ_PATTERNS));
			$this->addFound('pronominal', $file, $this->findPronominal($texts));

			$patterns = [];

			foreach($lexicon as [$word, $scopes]) {

				foreach($scopes as $scope) {

					if(str_starts_with($file, $scope.'/')) {
						$patterns[] = '/(?<!\p{L})'.preg_quote($word, '/').'(?!\p{L})/iu';
						break;
					}

				}

			}

			$this->addFound('lexicon', $file, $this->match($texts, $patterns));

		}

	}

	/**
	 * Les mots refusés des lignes « confirmé » de `.claude/lexique/*.md`, chacun avec sa portée : la
	 * colonne Portée, ou la ligne « Portée par défaut » du fichier quand la colonne est vide.
	 *
	 * @return array<int, array{0: string, 1: string[]}>
	 */
	private function getLexicon(): array {

		$files = glob(SentinelLib::getRoot().'/.claude/lexique/*.md') ?: [];

		$lexicon = [];

		foreach($files as $path) {

			$content = file_get_contents($path);

			$scopeDefault = [];

			if(preg_match('/^Portée par défaut : `([^`]+)`/mu', $content, $match) === 1) {
				$scopeDefault = [$match[1]];
			}

			$columns = NULL;

			foreach(explode("\n", $content) as $line) {

				if(str_starts_with($line, '|') === FALSE) {
					continue;
				}

				$cells = array_map('trim', explode('|', trim($line, " \t|")));

				if($columns === NULL) {
					$columns = array_flip($cells);
					continue;
				}

				if(preg_match('/^[-: ]+$/', implode('', $cells)) === 1) {
					continue;
				}

				$this->lexiconRows++;

				if($cells[$columns['État']] !== 'confirmé') {
					continue;
				}

				$scopes = array_filter(array_map(fn($scope) => trim($scope, " `"), explode(',', $cells[$columns['Portée']])));

				foreach(explode(',', $cells[$columns['Mots refusés']]) as $word) {

					$word = preg_replace('/^[\s«»`"]+|[\s«»`"]+$/u', '', $word);

					if($word !== '') {
						$lexicon[] = [$word, $scopes ?: $scopeDefault];
					}

				}

			}

		}

		return $lexicon;

	}

	/**
	 * @param array<int, array{0: int, 1: string}> $texts
	 * @return int[]
	 */
	private function match(array $texts, array $patterns): array {

		$lines = [];

		foreach($texts as [$line, $text]) {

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
	 * Les textes qui portent une forme pronominale hors de PRONOMINAL_ALLOWED.
	 *
	 * @param array<int, array{0: int, 1: string}> $texts
	 * @return int[]
	 */
	private function findPronominal(array $texts): array {

		$lines = [];

		foreach($texts as [$line, $text]) {

			preg_match_all(self::PRONOMINAL_PATTERN, $text, $matches);

			foreach($matches[1] as $verb) {

				if(preg_match(self::PRONOMINAL_ALLOWED, $verb) === 0) {
					$lines[] = $line;
					break;
				}

			}

		}

		return $lines;

	}

	/**
	 * Les chaînes à guillemets doubles et les gabarits d'un JS, avec la ligne où ils s'ouvrent. Une
	 * barre oblique de littéral d'expression régulière n'est pas reconnue : un guillemet dans `/"/`
	 * ouvre une chaîne qui se ferme au guillemet suivant ou à la fin de la ligne.
	 *
	 * @return array<int, array{0: int, 1: string}>
	 */
	private function findJsTexts(string $code): array {

		$texts = [];
		$line = 1;
		$length = strlen($code);

		for($i = 0; $i < $length; $i++) {

			$char = $code[$i];

			if($char === "\n") {
				$line++;
				continue;
			}

			if($char === '/' and ($code[$i + 1] ?? '') === '/') {
				$end = strpos($code, "\n", $i);
				$i = ($end === FALSE ? $length : $end) - 1;
				continue;
			}

			if($char === '/' and ($code[$i + 1] ?? '') === '*') {
				$end = strpos($code, '*/', $i + 2);
				$end = ($end === FALSE) ? $length : $end + 2;
				$line += substr_count($code, "\n", $i, $end - $i);
				$i = $end - 1;
				continue;
			}

			if(in_array($char, ['\'', '"', '`'], TRUE) === FALSE) {
				continue;
			}

			$start = $line;
			$text = '';

			for($i++; $i < $length and $code[$i] !== $char; $i++) {

				if($code[$i] === '\\') {

					$i++;

					if(($code[$i] ?? '') === "\n") {
						$line++;
					}

					$text .= $code[$i] ?? '';
					continue;

				}

				if($code[$i] === "\n") {

					$line++;

					if($char !== '`') {
						break;
					}

				}

				$text .= $code[$i];

			}

			if($char !== '\'') {
				$texts[] = [$start, $text];
			}

		}

		return $texts;

	}

	/** @return int[] */
	private function findBrandElision(array $tokens): array {

		$lines = [];

		foreach($tokens as $token) {

			if(preg_match('/d\\\\?[\'’]Ouvretaferme/iu', self::getString($token) ?? '') === 1) {
				$lines[] = $token[2];
			}

		}

		return $lines;

	}

	/**
	 * Un tiret cadratin dans le texte à traduire, premier argument de `s()` ou `p()`.
	 *
	 * @return int[]
	 */
	private function findEmDash(array $tokens): array {

		$lines = [];

		foreach($tokens as $i => [$type, $text, $line]) {

			if(
				$type !== T_STRING or
				($text !== 's' and $text !== 'p') or
				($tokens[$i + 1][0] ?? NULL) !== '(' or
				in_array($tokens[$i - 1][0] ?? NULL, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], TRUE)
			) {
				continue;
			}

			$closing = SentinelLib::getClosing($tokens, $i + 1);

			for($j = $i + 2; $j < $closing and $tokens[$j][0] !== ','; $j++) {

				if(str_contains(self::getString($tokens[$j]) ?? '', '—')) {
					$lines[] = $tokens[$j][2];
					break;
				}

			}

		}

		return $lines;

	}

	public function testDetectors(): void {

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			$a = s("Le compte d'Ouvretaferme");
			$b = s('Le compte d\'Ouvretaferme').s("Le compte de Ouvretaferme");
			$c = s("Une valeur — une autre", ['x' => '—']);
			$d = '<span>—</span>'.p("Un — deux", "Des — deux", 2);
			PHP);

		$this->assertEquals([2, 3], $this->findBrandElision($tokens), 'brandElision');
		$this->assertEquals([4, 5], $this->findEmDash($tokens), 'emDash');

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			// La fiche ne porte pas de prix de cession
			$a = s("La fiche de ce bien ne porte pas de prix de cession");
			$b = s('Chacune passe sur la planche '.'de même rang', ['x' => 'de même rang']);
			$c = p("Une ligne", "{value} lignes portent une remise", 2);
			$d = $e->s("La fiche ne porte rien").'Le compte porte';
			$f = s("La livraison porte deux modes, la ligne est validée");
			PHP);

		$texts = self::findTexts($tokens);

		$this->assertEquals([3, 4, 5, 5, 7], array_column($texts, 0), 'findTexts');
		$this->assertEquals([3, 5], $this->match($texts, self::OBJECT_VERB_PATTERNS), 'objectVerb');
		$this->assertEquals([4], $this->match($texts, self::REDRESSED_PATTERNS), 'redressed');

		$texts = $this->findJsTexts(<<<'JS'
			// Une ligne porte "de même rang"
			const a = 'La fiche porte "rien"';
			/* "de même rang"
			   sur deux lignes */
			const b = "Veuillez choisir";
			const c = `Le produit passe
			sur une offre ${"de même rang"}`;
			const d = "Comptabilité : " + reference;
			JS);

		$this->assertEquals([[5, 'Veuillez choisir'], [6, "Le produit passe\nsur une offre \${\"de même rang\"}"], [8, 'Comptabilité : ']], $texts, 'findJsTexts');
		$this->assertEquals([6], $this->match($texts, self::REDRESSED_PATTERNS), 'redressed js');
		$this->assertEquals([5], $this->match($texts, self::VEUILLEZ_PATTERNS), 'veuillez js');

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			// Veuillez noter que ce commentaire n'est pas lu
			$a = s("Aucun fichier n'a été reçu, veuillez en choisir un");
			$b = s('Veuillez choisir une date').p("Un produit", "Veuillez retirer {value} produits", 2);
			$c = '<p>Veuillez patienter</p>'.s("Choisissez une date");
			PHP);

		$this->assertEquals([3, 4, 4], $this->match(self::findTexts($tokens), self::VEUILLEZ_PATTERNS), 'veuillez');

		$tokens = SentinelLib::getTokens(<<<'PHP'
			<?php
			// Le produit se vend en boutique
			$a = s("Ce produit se vend en boutique et en caisse");
			$b = s("La fiche s'ouvre").s("Le stock s'est réparti").s("Il peut se vendre");
			$c = s("S'il manque une date, connectez-vous").s("Vous devez vous inscrire");
			$d = s("Il s'agit d'une erreur").p("Une personne s'est inscrite", "{value} personnes se sont connectées", 2);
			$e = s("Les réglages s'y modifient").s("Une erreur s'est produite").s("Pour se connecter").s("Elle s'adresse à vous");
			PHP);

		$this->assertEquals([3, 4, 4, 4, 7], $this->findPronominal(self::findTexts($tokens)), 'pronominal');

	}

	public function testBrandElision(): void {
		$this->assertRatchet('brandElision', [], 'élision sur la marque, écrire « de Ouvretaferme »');
	}

	public function testEmDash(): void {
		$this->assertRatchet('emDash', self::EM_DASH, 'tiret cadratin dans un texte');
	}

	public function testObjectVerb(): void {
		$this->assertRatchet('objectVerb', self::OBJECT_VERB, 'un objet sujet d\'un verbe du modèle (« la fiche ne porte pas », « naît », « désigner ») : dire ce que l\'utilisateur voit ou fait, « aucun prix de cession n\'est saisi pour ce bien »');
	}

	public function testRedressed(): void {
		$this->assertRatchet('redressed', self::REDRESSED, 'forme redressée (« de même rang », « passer sur une offre ») : écrire le rang de la planche, ou ce que fait l\'offre');
	}

	public function testVeuillez(): void {
		$this->assertRatchet('veuillez', self::VEUILLEZ, 'formule « Veuillez », refusée le 2026-10-16 : écrire à l\'impératif, « Choisissez une date »');
	}

	public function testPronominal(): void {
		$this->assertRatchet('pronominal', self::PRONOMINAL, 'forme pronominale à sens passif (« le produit se vend », « la fiche s\'ouvre ») : dire qui fait le geste, « vous vendez ce produit », ou passer au passif, « il est calculé » (skill redacteur)');
	}

	public function testLexicon(): void {

		// Le lexique est un outil de l'équipe : LEXICON compte ce qu'il refuse dans son dépôt.
		if(SentinelLib::isRemovedByExport('.claude/lexique/')) {
			$this->notApplicable('copie publiée : le lexique de .claude/lexique/ n\'en fait pas partie');
		}

		$this->assertTrue($this->lexiconRows > 0, 'aucune ligne lue dans les tableaux de .claude/lexique/*.md, la règle des mots refusés ne voit plus rien : rétablir les fichiers ou leur en-tête « | Objet ou geste (code) | … | Mots refusés | Portée | Fondement | État | »');
		$this->assertRatchet('lexicon', self::LEXICON, 'mot refusé par une ligne « confirmé » de .claude/lexique/ pour ce package : employer le mot de l\'utilisateur que donne la même ligne');

	}

}
?>
