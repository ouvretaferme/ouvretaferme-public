<?php
namespace portability;

class RequestUi {

	/**
	 * Le bloc de la page des exports, sous l'ancre où mène le courriel. Une archive en préparation ne propose rien :
	 * une seconde demande n'en ferait pas une autre. Une carte seule prend toute la largeur, la grille de deux ne
	 * sert qu'à l'archive prête, qui en porte deux.
	 */
	public function export(Request $eRequest): string {

		$eStructure = $eRequest['structure'];

		$h = '<h3 class="mt-2" id="archive">'.s("L'archive intégrale").'</h3>';

		switch($eRequest['status']) {

			case Request::PREPARING :
				$h .= '<div class="util-deck util-deck-aside-below-xs-down">';
					$h .= \main\DesignUi::getDeckHead('hourglass-split', 'commercialisation', s("Archive en préparation"), self::getPreparing($eRequest), aside: self::getBadge('info', s("En préparation")));
				$h .= '</div>';
				break;

			case Request::READY :
				$h .= '<div class="util-cards util-cards-2">';
					$h .= '<a href="'.self::urlUnlock($eRequest).'" class="util-deck util-deck-aside-below-xs-down">';
						$h .= \main\DesignUi::getDeckHead('file-earmark-zip', 'commercialisation', s("Télécharger l'archive"), s("{size}, jusqu'au {date}", ['size' => \util\TextUi::size($eRequest['size']), 'date' => \util\DateUi::numeric($eRequest['lastDay'], \util\DateUi::DATE)]), 'chevron-right', self::getBadge('success', s("Prête")));
					$h .= '</a>';
					$h .= self::getRequestEntry($eStructure, 'archive', s("Préparer une nouvelle archive"), s("L'archive actuelle sera effacée, et la nouvelle préparée dans la nuit."));
				$h .= '</div>';
				break;

			case Request::FAILED :
				$h .= self::getRequestEntry($eStructure, 'exclamation-triangle', s("Préparer l'archive"), s("L'archive demandée le {date} n'a pas pu être préparée.", ['date' => \util\DateUi::numeric($eRequest['createdAt'], \util\DateUi::DAY_MONTH)]), self::getBadge('danger', s("Échec")));
				break;

			case Request::NONE :
				$h .= self::getRequestEntry($eStructure, 'archive', s("Préparer l'archive"), s("Les données de la structure en SQL, sans les fichiers envoyés, préparées la nuit suivant votre demande."));
				break;

		}

		return $h;

	}

	private static function getRequestEntry(\structure\Structure $eStructure, string $icon, string $title, string $text, ?string $aside = NULL): string {

		$h = '<a data-ajax="/portability/request:doCreate" post-structure="'.$eStructure['id'].'" class="util-deck util-deck-aside-below-xs-down">';
			$h .= \main\DesignUi::getDeckHead($icon, 'commercialisation', $title, $text, 'chevron-right', $aside);
		$h .= '</a>';

		return $h;

	}

	private static function getBadge(string $tint, string $label): string {
		return '<span class="badge badge-'.$tint.' badge-dot">'.$label.'</span>';
	}

	/**
	 * Le matin où l'archive sera prête, celui qui finit la nuit de préparation : ce matin pour une demande faite
	 * avant la fin du service du runner, demain matin sinon (`RequestLib::getNight()`).
	 */
	private static function getPreparing(Request $eRequest): string {

		if($eRequest['night']['to'] === \Clock::date()) {
			$h = s("Votre archive sera prête ce matin.");
		} else {
			$h = s("Votre archive sera prête demain matin.");
		}

		return $h.' '.s("Vous recevrez un e-mail.");

	}

	public function getArchiveName(\structure\Structure $eStructure, Request $eRequest): string {
		return 'structure-'.$eStructure['id'].'-'.substr($eRequest['readyAt'], 0, 10).'.tar.gz';
	}

	public static function urlUnlock(Request $eRequest): string {
		return '/portability/request:unlock?id='.$eRequest['id'];
	}

	public static function getReadyMail(\structure\Structure $eStructure, Request $eRequest): array {

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("L'archive de {value} que vous avez demandée le {date} est prête.", ['value' => encode($eStructure['name']), 'date' => \util\DateUi::numeric($eRequest['createdAt'], \util\DateUi::DATE)]).'</p>';

		return \main\MailSoftwareUi::format(
			s("L'archive de {value} est prête", $eStructure['name']),
			$content,
			facts: [
				s("Taille") => \util\TextUi::size($eRequest['size']),
				s("Téléchargeable jusqu'au") => \util\DateUi::numeric($eRequest['lastDay'], \util\DateUi::DATE),
			],
			buttonLabel: s("Voir l'archive"),
			buttonUrl: \Lime::getUrl().\structure\StructureUi::urlDataExport($eStructure).'#archive'
		);

	}

	/**
	 * Le fichier texte de l'archive, en texte brut : aucun nom n'y est encodé pour une page. La commande vise
	 * docker/install.sh --archive, qui pose une installation neuve où la structure est seule : ses identifiants, ceux de
	 * l'installation qui écrit l'archive, n'y heurtent rien.
	 */
	public static function getReadme(\structure\Structure $eStructure, \user\User $eUserAdmin, array $head, string $preparedAt): string {

		if($eUserAdmin->empty()) {
			$account = s("l'identifiant et le mot de passe du premier administrateur de votre structure sont affichés");
		} else {
			$account = s("l'identifiant et le mot de passe du premier administrateur de votre structure, {value}, sont affichés", $eUserAdmin['firstName'] === NULL ? $eUserAdmin['lastName'] : $eUserAdmin['firstName'].' '.$eUserAdmin['lastName']);
		}

		$lines = [
			s("Archive de la structure {value}", $eStructure['name']),
			s("Cette archive a été préparée le {date}. Elle suit la version {version} du format d'export de Ouvretaferme.", ['date' => \util\DateUi::numeric($preparedAt), 'version' => $head['version']]),
			'',
			s("commune.sql contient vos données de la base commune à toutes les structures, dont la fiche de votre structure, vos produits et les comptes de votre équipe. Les comptes y sont sans adresse e-mail ni mot de passe."),
			s("structure.sql contient la base de données propre à votre structure."),
			'',
			s("Installez cette archive dans une installation neuve de Ouvretaferme, dans sa version du {date}. Depuis le dossier du code de Ouvretaferme, lancez la commande suivante, avec le chemin du fichier .tar.gz qui contient ce texte :", ['date' => \util\DateUi::numeric($preparedAt, \util\DateUi::DATE)]),
			'bash docker/install.sh --archive <chemin du fichier .tar.gz>',
			'',
			s("L'installation ne contient alors que votre structure. À la fin, {account}. L'archive ne contient pas les adresses e-mail des comptes : l'identifiant est une adresse inventée, remplacez-la par la vôtre dans les réglages du compte. Notez le mot de passe, une relance de l'installation ne l'affiche plus.", ['account' => $account]),
			s("Une installation qui a déjà une base est refusée, celle du site de démo comprise : pour installer à côté, placez OTF_SUFFIX=-archive devant la commande."),
			s("Pour mettre ensuite l'installation au niveau d'une version plus récente du code, relancez bash docker/install.sh, sans argument. Si vous avez placé OTF_SUFFIX=-archive devant la commande d'installation, placez-le aussi devant celle-ci."),
			'',
			s("Sans Docker, suivez la section « Installer l'archive d'une structure » de INSTALL.md."),
			'',
		];

		return implode("\n", $lines);

	}

}
?>
