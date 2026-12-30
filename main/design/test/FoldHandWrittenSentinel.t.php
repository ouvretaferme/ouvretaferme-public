<?php
namespace design;

/**
 * Test-sentinelle : un pli s'écrit par `\main\DesignUi::getFold()`, sa tête par `getFoldHead()`, et le groupe plié
 * par un lien par `getFoldLinked()`, jamais par un `util-fold` ni un `util-fold-head` écrits à la main. La tête se
 * relève aussi seule : elle s'écrit sans le pli quand c'est un autre élément qui porte util-fold-open, comme une
 * tuile du réglage de l'accueil.
 *
 * La forme du relevé et ce qu'il ne voit pas sont dans `ComponentHandWrittenSentinelTest`. Le rang de grille
 * (`util-fold-row`) a sa propre sentinelle, `FoldSentinel`, et le chevron la sienne, `FoldChevronSentinel`. Le pli
 * créé en JavaScript (`seriesSheet.js`) reste à la relecture.
 *
 * Une seconde règle garde la forme de la tête : elle est un `<button type="button">`, jamais un `<a>` (avec ou sans
 * href, le clavier ne l'atteint pas sans href et le lecteur d'écran n'y lit pas un bouton), et un `<button>` de tête
 * porte son `type="button"`, sans quoi il envoie le formulaire qui l'enveloppe. Le relevé lit la chaîne qui ouvre la
 * balise. Une tête qui ne s'écrit pas ainsi se déclare par fichier (`HEAD_DECLARED`) avec sa
 * raison, et la déclaration ne peut que baisser. Une tête écrite en plusieurs chaînes, dont la balise et la classe ne
 * tiennent pas dans la même, reste à la relecture.
 *
 * Lancement : dev/test package=design file=FoldHandWrittenSentinel
 */
class FoldHandWrittenSentinelTest extends ComponentHandWrittenSentinelTest {

	const RULE = 'foldHandWritten';

	const WORD = 'util-fold';

	const PATTERN = '/(?<![\w.-])util-fold(?:-head)?(?![\w-])/';

	const MESSAGE = 'pli écrit à la main (le code fait foi : l\'écrire par \\main\\DesignUi::getFold() et getFoldHead(), ou déclarer dans HAND_WRITTEN, avec sa raison, une forme qu\'ils ne rendent pas)';

	const HAND_WRITTEN = [
		// La rubrique de formulaire repliée de cards(), sa tête un button dans le h3 : framework/util n'importe rien de main/,
		// getFoldHead() n'y est pas à portée
		'framework/util/ui/Form.u.php' => 2,
		'crop/series/ui/Series.u.php' => 1,
		// Le pli en span, dans une ligne de règlements que des <br /> séparent : un div y ajouterait une ligne vide
		'commercialisation/payment/ui/PaymentTransaction.u.php' => 1,
		// Le total du temps d'une intervention, son chevron entre la durée et le prévu, que getFoldHead() pose en dernier
		'production/planning/ui/TaskDetail.u.php' => 1,
		// La cellule du nom d'une espèce des Récoltes, qui déplie son détail : son chevron suit le nom, sur la première des
		// deux lignes de la cellule, là où getFoldHead() le poserait après la seconde (retour 84)
		'production/planning/ui/HarvestPlant.u.php' => 1,
		// Le rang de tableau qui se déplie en carte au téléphone : le <tr> est le pli, que getFold() rend en div autour d'un
		// util-fold-content, et sa tête passe déjà par getFoldHead('')
		'accounting/invoicing/ui/Admin.u.php' => 1,
		'commercialisation/payment/ui/Wallet.u.php' => 1,
		'internal/securing/ui/Admin.u.php' => 1,
		'main/admin/ui/AccountingStructure.u.php' => 1,
		'accounting/company/ui/AccountingHelp.u.php' => 1,
		'framework/api/ui/Admin.u.php' => 4,
		'framework/api/ui/ClientRequest.u.php' => 1,
		'framework/dev/ui/ErrorMonitoring.u.php' => 1,
		'main/admin/ui/Statistic.u.php' => 2,
		'main/analyze/ui/Report.u.php' => 1,
		// Le même rang, en div : la culture se déplie sur ses sources au téléphone, et ses cellules restent celles du tableau
		'production/toolbox/ui/Fertilization.u.php' => 1,
		// La ligne d'un pluviomètre ou d'un compteur, qui déplie sa saisie sur l'accueil des outils au téléphone : ses cellules
		// sont celles du tableau, et le geste de sa tête passe par getFoldHead()
		'production/toolbox/ui/Tool.u.php' => 1,
	];

	const HEAD_RULE = 'foldHeadNotButton';

	const HEAD_MESSAGE = 'tête de pli qui n\'est pas un <button type="button"> (l\'écrire par \\main\\DesignUi::getFoldHead(), ou déclarer dans HEAD_DECLARED, avec sa raison, la tête qui attend son lot)';

	/**
	 * Une tête de pli en `<a`, ou en `<button` sans type, dans une même chaîne : la balise qui s'ouvre puis la classe
	 * `util-fold-head`, sans fermer la balise entre les deux.
	 */
	const HEAD_PATTERN = '/<a\b[^<>]*(?<![\w.-])util-fold-head(?![\w-])|<button\b(?=[^<>]*(?<![\w.-])util-fold-head(?![\w-]))(?![^<>]*(?<![\w-])type\s*=\s*\\\\?[\x22\x27]button\\\\?[\x22\x27])/';

	const HEAD_DECLARED = [];

	public function init() {

		parent::init();

		foreach($this->getPhpTokens(['util-fold-head']) as $file => $tokens) {

			// Les fichiers que la première règle écarte sont lus ici : les fonctions qui rendent les têtes y vivent
			if(str_ends_with($file, '.t.php')) {
				continue;
			}

			$this->addFound(static::HEAD_RULE, $file, self::findLines($tokens, static::HEAD_PATTERN));

		}

	}

	public function testHeadIsAButton(): void {

		$this->assertRatchet(static::HEAD_RULE, static::HEAD_DECLARED, static::HEAD_MESSAGE);

	}

	/**
	 * Le témoin refusé et le témoin accepté de la seconde règle : un lien sans href, un lien avec href, un bouton sans
	 * type ou de type autre que button (classe avant ou après l'attribut, `data-type` compris) sont relevés, un bouton
	 * typé, une tête assemblée par `getFoldHead()` et un `<a>` qui n'est pas une tête ne le sont pas.
	 */
	public function testHeadDetector(): void {

		$this->assertEquals([2, 3, 4, 5, 6, 13, 14, 15], self::findLines(\dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			$h = '<a class="util-fold-head" onclick="x">';
			$h = '<a href="/x" class="mb-0 util-fold-head">';
			$h = '<button class="util-fold-head">';
			$h = '<button onclick="x" class="util-fold-head mb-0">';
			$h = "<a  class=\"util-fold-head {\$class}\">";
			$h = '<button type="button" class="util-fold-head">';
			$h = '<button class="util-fold-head" type="button">';
			$h = '<button class="btn" type="submit">'.\main\DesignUi::getFoldHead($label);
			$h = '<a href="/x" class="btn">'.'<span class="util-fold-head">';
			// <a class="util-fold-head">
			$h = '<button class="util-fold-head-x">';
			$h = '<a class="x util-fold-head">';
			$h = '<button type="submit" class="util-fold-head">';
			$h = '<button data-type="button" class="util-fold-head">';
			PHP), self::HEAD_PATTERN));

	}

	public function testDetector(): void {

		$this->assertEquals([2, 3, 4, 5, 10], self::findLines(\dev\SentinelLib::getTokens(<<<'PHP'
			<?php
			$h = '<div class="util-fold">';
			$h .= '<div class="util-fold'.($open ? ' util-fold-open' : '').' mt-2">';
			$h .= "<div class=\"util-block util-fold {$class}\">";
			$classes .= ' util-fold';
			$h .= \main\DesignUi::getFold(\main\DesignUi::getFoldHead($label), $content, $open, 'mt-2');
			$h .= '<button type="button" '.attr('onclick', 'this.closest(".util-fold").classList.toggle("util-fold-open")').'>';
			$h .= '<div class="util-fold-content util-fold-row util-fold-sm-down">';
			$h .= '<style>.util-fold { }</style>';
			$h .= '<button type="button" class="util-fold-head mb-0" '.attr('onclick', 'this.closest(".dashboard-setting-fold").classList.toggle("util-fold-open")').'>';
			// <div class="util-fold">
			PHP), self::PATTERN));

	}

}
?>
