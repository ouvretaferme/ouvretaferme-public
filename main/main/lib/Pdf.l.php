<?php
namespace main;

/**
 * Le générateur de PDF du produit : Puppeteer (`main/main/nodejs/pdf.js`) imprime une route
 * `->remote()` dont l'adresse est signée ici.
 *
 * Il vit dans `main`, publié, pour que les packages publiés l'appellent sans passer par `selling`, qui
 * est fermé (`ClosedBoundarySentinel`). `selling\PdfLib::build()` lui délègue, ce qui laisse ses
 * appelants tels quels. La clé de signature reste `'selling'` : c'est celle que portent les routes
 * distantes de tout le parc et le secret de production, qu'un autre nom obligerait à changer.
 */
class PdfLib {

	private static bool $cutOff = FALSE;

	/**
	 * Marque les PDF d'une instance qui n'est pas coupée, le temps d'un test ou d'un échantillon. Il ne lève
	 * jamais la marque d'une instance coupée : `execute()` lit d'abord le verrou de l'instance, que rien ne retire.
	 */
	public static function setCutOff(bool $cutOff): void {
		self::$cutOff = $cutOff;
	}

	/**
	 * Le seul lanceur de `pdf.js`, et la seule lecture du verrou de l'instance pour lui : sur une instance
	 * coupée, chaque page de chaque PDF porte « SANS VALEUR LÉGALE ». Un générateur qui composerait sa propre
	 * commande ne dirait pas le verrou : `pdf.js` refuse d'imprimer sans `--cutOff`, pour que ce contournement
	 * échoue au lieu de rendre un document sans marque.
	 *
	 * `--domain` borne le Chrome de `pdf.js` au domaine du site (`main/main/nodejs/cutoff.js`), sur toute instance.
	 * Une instance dont le domaine est inconnu ne lance rien : le filtre n'aurait rien à admettre, et le PDF partirait
	 * d'un Chrome qui joint toute adresse que la page cite.
	 *
	 * `$arguments` porte les arguments de `pdf.js` par leur nom, sans les tirets. Rend son code de sortie,
	 * dont `render()` décide, et ce qu'il a écrit dans `$output`.
	 *
	 * `ChromeLib::run()` porte la commande : sur une instance coupée, il plafonne le nombre de Chrome et borne la
	 * durée du rendu.
	 */
	public static function execute(array $arguments, ?array &$output = NULL): int {

		$arguments['cutOff'] = (MainSetting::isCutOff() or self::$cutOff) ? '1' : '0';
		$arguments['domain'] = (string)\Lime::getDomain();

		if($arguments['domain'] === '') {
			throw new \Exception('The domain of the instance is unknown, pdf.js is not launched');
		}

		// La dev n'a pas les fichiers des médias : la page d'un PDF y cite le logo sur ceux de la production
		// (`PdfUi::getLogo()`), que le filtre refuserait sinon. `cutoff.js` l'ignore sur une instance coupée.
		if(LIME_ENV === ENV_DEV) {
			$arguments['hosts'] = 'media.ouvretaferme.org';
		}

		return ChromeLib::run(ChromeLib::PDF, $arguments, $output);

	}

	/**
	 * `$footer` est un gabarit Puppeteer, répété en bas de chaque page hors du flux
	 * du document : c'est le seul endroit d'où une pagination peut être juste, le
	 * document HTML ignorant où il sera coupé. Les documents comptables passent le
	 * leur depuis `overview\PdfLib`, les autres n'en avaient aucun et écrivaient
	 * « Page 1 » en dur, faux dès la deuxième page.
	 */
	public static function build($url, ?string $filename = NULL, ?string $width = NULL, ?string $footer = NULL): ?string {

		$lock = 'pdf-'.$url;

		return \Cache::redis()->lock(
			$lock,
			function() use($filename, $url, $width, $footer, $lock) {

				try {

					$url = \Lime::signRemote('selling', $url);

					$arguments = [
						'url' => \Lime::getUrl().$url,
						'filename' => $filename,
					];

					if($width !== NULL) {
						$arguments['width'] = $width;
					}

					if($footer !== NULL) {
						$arguments['footer'] = rawurlencode($footer);
					}

					return self::render($arguments);

				} finally {
					\Cache::redis()->delete($lock);
				}

			},
			fn() => throw new \FailAction('main\Pdf::fileLocked'),
			\main\MainSetting::PDF_LOCK_TIMEOUT
		);

	}

	/**
	 * Imprime `$arguments` par `execute()` dans un fichier temporaire et rend son contenu. Lève quand `pdf.js` sort
	 * en erreur : sans fichier, `file_get_contents()` rendrait FALSE, que le type de retour convertirait en chaîne
	 * vide, et le document passerait pour généré.
	 *
	 * `tempnam()` crée le fichier vide qu'il nomme, et `pdf.js` écrit sous un nom voisin en `.pdf` : les deux se
	 * retirent, rendu réussi ou non, pour ne rien laisser dans /tmp, ni fichier vide ni document d'une structure.
	 *
	 * `$directory` remplace le dossier temporaire du système pour un test qui vérifie que rien n'y reste : ce dossier
	 * reçoit en même temps les rendus des autres processus.
	 *
	 * La page vide d'un test (`setBlank()`) se lit ici et non dans `build()` : un générateur qui signe son adresse d'une
	 * autre clé que `'selling'` ne passe que par `render()`.
	 */
	public static function render(array $arguments, ?string $directory = NULL): string {

		if(self::$blank) {
			return self::BLANK;
		}

		$reserved = tempnam($directory ?? sys_get_temp_dir(), 'pdf-');
		$file = $reserved.'.pdf';

		try {

			$code = self::execute(['destination' => $file] + $arguments, $output);

			if($code !== 0) {
				throw new \Exception('PDF not generated, pdf.js exited with '.$code.': '.implode("\n", array_slice($output, 0, 5)));
			}

			$content = is_file($file) ? file_get_contents($file) : FALSE;

			if($content === FALSE) {
				throw new \Exception('PDF not generated, pdf.js exited with 0 without writing '.$file);
			}

			return $content;

		} finally {

			foreach([$reserved, $file] as $path) {
				if(is_file($path)) {
					unlink($path);
				}
			}

		}

	}

	/**
	 * Une page A4 vide, que `facturx.js` sait lire : une facture générée par un test garde son Factur-X et son
	 * contenu enregistré, sans qu'aucun rendu ne soit demandé.
	 */
	private const BLANK = "%PDF-1.4\n"
		."1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
		."2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n"
		."3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>\nendobj\n"
		."xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000058 00000 n \n0000000115 00000 n \n"
		."trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n186\n%%EOF\n";

	private static bool $blank = FALSE;

	/**
	 * Fait rendre `BLANK` à `render()`, le temps d'un test qui laisse le produit générer un document : le rendu passe
	 * par une adresse de www.dev, qui ne voit pas ce qui est resté dans la transaction du test. Seul le lanceur de
	 * tests peut la poser : en production, des factures émises sans leur contenu seraient irréparables.
	 */
	public static function setBlank(bool $blank): void {

		if($blank and \dev\TestLib::$running === NULL) {
			throw new \Exception('A blank PDF is only rendered under the test runner');
		}

		self::$blank = $blank;

	}

}
?>
