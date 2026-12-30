<?php
namespace learning;

/**
 * La feuille d'émargement des séances en présentiel d'une date (lot L8e-1, planche L8e bloc A ;
 * lot date-mixte), à la charte des PDF
 * (`main\PdfUi`), au nom du réseau : les personnes confirmées, rangées par nom, une case par
 * demi-journée, puis trois lignes vides pour qui vient sans être inscrit et les encadrants. Chacun
 * des trois groupes porte un titre de même forme, que la table dessine autrement qu'un nom (retour de
 * recette du 01/10 : « segmentation Stagiaire Sur place Encadrants pas claire »).
 *
 * La feuille se signe à la main et revient déposée par le réseau (lot L8e-2) : elle ne porte ni
 * adresse ni téléphone, seulement ce qui identifie la personne qui signe.
 *
 * Le pied ne porte pas la page : elle se numérote sur chaque page par le gabarit de Puppeteer
 * (`PdfUi::getPagingFooter()`), comme le relevé.
 *
 * Une date en émargement électronique rend la même feuille, signée (planche du 18/12) : chaque case
 * porte la signature de sa demi-journée et son heure, sans les lignes des non inscrits, puis la
 * contresignature de l'encadrement, l'empreinte de la clôture et celle de la dernière ligne du journal
 * d'audit en pied, le journal se téléchargeant à part en CSV (`DateSigningLogUi::getExport()`). Les figures du haut, libellé d'abord, horaires par demi-journée et
 * adresse sous le nom du lieu, valent pour les deux feuilles.
 */
class SheetUi {

	public static function getFilename(Date $eDate): string {
		return s("feuille-emargement-{value}", $eDate['id']).'.pdf';
	}

	/**
	 * `$halfDays` vient de `DateLib::getHalfDays()`, les personnes de
	 * `DateEnrollmentLib::getConfirmedByDate()`, déjà rangées.
	 *
	 * @param array<string, string[]> $halfDays
	 */
	public function get(Date $eDate, \Collection $cDateEnrollment, \Collection $cStaff, \structure\Structure $eStructureCommunity, array $halfDays, string $issuedAt, ?bool $verified = NULL): string {

		$eCourse = $eDate['course'];
		$signed = $eDate->isSigningElectronic();

		$columns = array_sum(array_map(count(...), $halfDays));

		// Les marges de l'attestation et du relevé : `pdf.js` ne réserve que le bas de la page, pour
		// le pied paginé, et la règle `@page` l'emporte sur Puppeteer (`preferCSSPageSize`).
		$h = \main\PdfUi::getPage('15mm 18mm');

		$h .= \main\PdfUi::getHeader();
		$h .= \main\PdfUi::getStructure($eStructureCommunity, $signed ? s("Feuille d'émargement signée") : s("Feuille d'émargement"), encode($eCourse['name']));

		// Seules les séances en présentiel se signent (lot date-mixte) : la feuille ne dit qu'elles,
		// ses colonnes venant de `DateLib::getHalfDays()`, qui ne compte qu'elles aussi.
		$days = [];
		$hours = [];
		$places = [];

		foreach($eDate['cDateSequence'] as $eDateSequence) {

			if($eDateSequence['mode'] !== DateSequence::ONSITE) {
				continue;
			}

			$days[$eDateSequence->getDay()] = TRUE;
			$hours[self::getShortHours($eDateSequence)] = TRUE;
			// Une séance reprise d'une date d'avant le lieu obligatoire peut ne pas en porter.
			if($eDateSequence['place'] !== NULL) {
				$places[$eDateSequence['place']] = TRUE;
			}

		}

		$days = array_keys($days);

		$figures = [
			[$this->getDays($days), (count($days) > 1) ? s("Dates") : s("Date")],
			[implode('<br>', array_keys($hours)), s("Horaires")],
		];

		if($places !== []) {
			$figures[] = $this->getPlaces(array_keys($places));
		}

		$h .= $this->getFigures($figures);

		if($cStaff->notEmpty()) {
			$h .= '<p class="pdf-lede">'.$this->getStaffLede($cStaff).'</p>';
		}

		$h .= '<table class="pdf-sheet">';

			$h .= '<colgroup>';
				$h .= '<col>';
				$h .= str_repeat('<col class="pdf-sheet-sign">', $columns);
			$h .= '</colgroup>';

			$h .= $this->getHead($halfDays, $columns);

			// Le premier groupe n'est pas gardé d'un seul tenant : une liste de trente stagiaires ne tient
			// pas sur une page. Son titre suit l'en-tête du tableau, il ne peut donc pas finir seul en bas.
			$h .= '<tbody>';
				$h .= $this->getGroup(s("Stagiaires"), $columns);
				foreach($cDateEnrollment as $eDateEnrollment) {
					$name = '<b>'.$eDateEnrollment->getName().'</b><div class="util-annotation">'.DateEnrollmentUi::getStructure($eDateEnrollment).'</div>';
					$h .= $signed ? $this->getSignedLine($name, $halfDays, $eDateEnrollment['signatures']) : $this->getLine($name, $columns);
				}
			$h .= '</tbody>';

			// Un groupe que l'impression garde d'un seul tenant : son titre ne finit pas seul en bas de page.
			// En électronique, personne ne signe sans être inscrit : l'équipe ajoute la personne d'abord.
			if($signed === FALSE) {
				$h .= '<tbody class="util-print-break-inside-avoid">';
					$h .= $this->getGroup(s("Non inscrits"), $columns);
					$h .= str_repeat($this->getLine('', $columns), 3);
				$h .= '</tbody>';
			}

			if($cStaff->notEmpty() or $signed) {

				$h .= '<tbody class="util-print-break-inside-avoid">';
					$h .= $this->getGroup(s("Encadrants"), $columns);
					foreach($cStaff as $eStaff) {
						$staff = '<b>'.encode($eStaff['supervisor']['name']).'</b><div class="util-annotation">'.encode(mb_ucfirst($eStaff['role'])).'</div>';
						$h .= $signed ? '<tr><td>'.$staff.'</td><td colspan="'.$columns.'"></td></tr>' : $this->getLine($staff, $columns);
					}
					if($signed and $eDate['eDateSignatureCounter']->notEmpty()) {
						$h .= $this->getCounterLine($eDate['eDateSignatureCounter'], $columns);
					}
				$h .= '</tbody>';

			}

		$h .= '</table>';

		$h .= \main\PdfUi::getFooter(
			$eStructureCommunity,
			note: $signed ? $this->getSignedNote($eDate, $issuedAt, $verified) : s("Feuille éditée le {date}.", ['date' => \util\DateUi::numeric($issuedAt, \util\DateUi::DATE)])
		);

		return $h;

	}

	/**
	 * Les figures du haut, le libellé avant la valeur et plus petites que celles des autres documents : les
	 * horaires et l'adresse y tiennent sur plusieurs lignes.
	 */
	protected function getFigures(array $figures): string {

		$h = '<div class="pdf-figures pdf-figures-compact">';

			foreach($figures as $figure) {
				$h .= '<div>';
					$h .= '<div class="pdf-figure-label">'.encode($figure[1]).'</div>';
					$h .= '<div class="pdf-figure-value">'.$figure[0].'</div>';
					if(isset($figure[2])) {
						$h .= '<div class="pdf-figure-annotation">'.$figure[2].'</div>';
					}
				$h .= '</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le lieu, son nom en valeur et son adresse en petit dessous, la partie après la première virgule de ce
	 * que l'équipe a saisi. Plusieurs lieux se disent par leur nom seul.
	 *
	 * @param string[] $places
	 */
	protected function getPlaces(array $places): array {

		if(count($places) > 1) {
			return [implode('<br>', array_map(fn(string $place) => encode(explode(',', $place, 2)[0]), $places)), s("Lieux")];
		}

		$parts = explode(',', $places[0], 2);

		return [encode(trim($parts[0])), s("Lieu"), (count($parts) === 2) ? encode(trim($parts[1])) : NULL];

	}

	/**
	 * « 8h30-12h », les heures d'une séance au plus court.
	 */
	public static function getShortHours(DateSequence $eDateSequence): string {

		$format = function(string $datetime): string {

			$hour = (int)substr($datetime, 11, 2);
			$minute = substr($datetime, 14, 2);

			return $hour.'h'.(($minute === '00') ? '' : $minute);

		};

		return $format($eDateSequence['startAt']).'-'.$format($eDateSequence['endAt']);

	}

	/**
	 * Une ligne signée : chaque case porte la signature de sa demi-journée et son heure, le rattrapage dit
	 * comme tel, ou « Non signé ».
	 *
	 * @param array<string, DateSignature> $signatures par clé `DateSignature::getSlotKey()`
	 */
	protected function getSignedLine(string $name, array $halfDays, array $signatures): string {

		$h = '<tr><td>'.$name.'</td>';

			foreach($halfDays as $day => $halves) {

				foreach($halves as $half) {

					$eDateSignature = $signatures[DateSignature::getSlotKey($day, $half)] ?? new DateSignature();

					$h .= '<td class="pdf-sheet-sign">';

						if($eDateSignature->empty()) {
							$h .= '<span class="util-annotation">'.s("Non signé").'</span>';
						} else {
							$h .= DateSignatureUi::getSvg($eDateSignature, 'pdf-sheet-signature');
							$h .= '<div class="util-annotation">'.($eDateSignature['late']
								? s("Rattrapage {date} {time}", ['date' => \util\DateUi::numeric($eDateSignature['signedAt'], \util\DateUi::DAY_MONTH), 'time' => \util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE)])
								: \util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE)).'</div>';
						}

					$h .= '</td>';

				}

			}

		$h .= '</tr>';

		return $h;

	}

	protected function getCounterLine(DateSignature $eDateSignature, int $columns): string {

		$h = '<tr>';
			$h .= '<td><b>'.encode($eDateSignature['name']).'</b><div class="util-annotation">'.s("Contresigne la feuille").'</div></td>';
			$h .= '<td colspan="'.$columns.'" class="pdf-sheet-sign">';
				$h .= DateSignatureUi::getSvg($eDateSignature, 'pdf-sheet-signature');
				$h .= '<div class="util-annotation">'.s("{date} {time}", ['date' => \util\DateUi::numeric($eDateSignature['signedAt'], \util\DateUi::DATE), 'time' => \util\DateUi::textual($eDateSignature['signedAt'], \util\DateUi::TIME_HOUR_MINUTE)]).'</div>';
			$h .= '</td>';
		$h .= '</tr>';

		return $h;

	}

	/**
	 * Le pied d'une feuille signée : la clôture, l'empreinte groupée par quatre caractères, et ce que la
	 * vérification a rendu au moment de l'édition.
	 */
	protected function getSignedNote(Date $eDate, string $issuedAt, ?bool $verified): string {

		if($eDate['signingClosedAt'] === NULL) {
			return s("Feuille signée électroniquement dans Ouvretaferme, éditée le {date} avant sa clôture.", ['date' => \util\DateUi::numeric($issuedAt, \util\DateUi::DATE)]);
		}

		$eDate->expects(['signingLogLast']);

		$note = s("Signée électroniquement dans Ouvretaferme, close le {date} à {time}. Empreinte SHA-256 de la feuille : {hash}.", [
			'date' => \util\DateUi::numeric($eDate['signingClosedAt'], \util\DateUi::DATE),
			'time' => \util\DateUi::textual($eDate['signingClosedAt'], \util\DateUi::TIME_HOUR_MINUTE),
			'hash' => implode(' ', str_split($eDate['signingHash'], 4)),
		]);

		$note .= ' '.($verified
			? s("Empreintes vérifiées le {date}.", ['date' => \util\DateUi::numeric($issuedAt, \util\DateUi::DATE)])
			: s("La vérification du {date} a trouvé des signatures ou un journal différents de ceux de la clôture.", ['date' => \util\DateUi::numeric($issuedAt, \util\DateUi::DATE)]));

		if($eDate['signingLogLast'] !== NULL) {
			$note .= ' '.s("Empreinte de la dernière ligne du journal à l'édition : {hash}.", ['hash' => implode(' ', str_split($eDate['signingLogLast'], 4))]);
		}

		return $note;

	}

	/**
	 * Un jour par colonne groupée, puis ses demi-journées. Une date d'une seule demi-journée tient sur
	 * une ligne d'en-tête, le jour au-dessus de la demi-journée dans la même case.
	 */
	protected function getHead(array $halfDays, int $columns): string {

		$h = '<thead>';

			if($columns === 1) {

				$day = array_key_first($halfDays);

				$h .= '<tr>';
					$h .= '<th>'.s("Nom").'</th>';
					$h .= '<th class="pdf-sheet-sign">'.$this->getDay($day).'<br>'.$this->getHalf($halfDays[$day][0]).'</th>';
				$h .= '</tr>';

			} else {

				$h .= '<tr>';
					$h .= '<th rowspan="2">'.s("Nom").'</th>';
					foreach($halfDays as $day => $halves) {
						$h .= '<th colspan="'.count($halves).'" class="pdf-sheet-sign">'.$this->getDay($day).'</th>';
					}
				$h .= '</tr>';

				$h .= '<tr>';
					foreach($halfDays as $halves) {
						foreach($halves as $half) {
							$h .= '<th class="pdf-sheet-sign">'.$this->getHalf($half).'</th>';
						}
					}
				$h .= '</tr>';

			}

		$h .= '</thead>';

		return $h;

	}

	protected function getLine(string $name, int $columns): string {
		return '<tr><td>'.$name.'</td>'.str_repeat('<td class="pdf-sheet-sign"></td>', $columns).'</tr>';
	}

	/**
	 * Le titre d'un groupe, sur toute la largeur : la colonne des noms est nommée par l'en-tête, le
	 * groupe dit de qui il s'agit.
	 */
	protected function getGroup(string $title, int $columns): string {
		return '<tr class="pdf-sheet-group"><td colspan="'.($columns + 1).'">'.$title.'</td></tr>';
	}

	/**
	 * « 7 et 8 novembre 2026 », « Du 7 au 9 novembre 2026 », « 17 novembre 2026 » : sans le nom des
	 * jours, que les colonnes de la table portent, pour que la figure tienne sur une ligne et laisse
	 * à la page la hauteur des cases à signer.
	 *
	 * @param string[] $days les jours des séances en présentiel, `AAAA-MM-JJ`, dans l'ordre
	 */
	protected function getDays(array $days): string {

		$start = $days[0];
		$end = $days[count($days) - 1];

		$to = \util\DateUi::textual($end, \util\DateUi::DATE);

		if($start === $end) {
			return $to;
		}

		if(substr($start, 0, 7) === substr($end, 0, 7)) {
			$startNumber = (int)substr($start, 8, 2);
			$from = ($startNumber === 1) ? s("1er") : (string)$startNumber;
		} else if(substr($start, 0, 4) === substr($end, 0, 4)) {
			$from = \util\DateUi::textual($start, \util\DateUi::DAY_MONTH);
		} else {
			$from = \util\DateUi::textual($start, \util\DateUi::DATE);
		}

		return match(count($days)) {
			2 => s("{from} et {to}", ['from' => $from, 'to' => $to]),
			default => s("Du {from} au {to}", ['from' => $from, 'to' => $to]),
		};

	}

	/**
	 * « Samedi 7 novembre » : l'année est déjà dans les figures.
	 */
	protected function getDay(string $day): string {
		return DateUi::getDayName($day).' '.\util\DateUi::textual($day, \util\DateUi::DAY_MONTH);
	}

	protected function getHalf(string $half): string {

		return match($half) {
			DateLib::MORNING => s("Matin"),
			DateLib::AFTERNOON => s("Après-midi"),
		};

	}

	/**
	 * « Encadrée par Julie Fabre, formatrice et Claire Moulin, conseillère bio. » Le rôle tel que le
	 * réseau l'a saisi.
	 */
	protected function getStaffLede(\Collection $cStaff): string {

		$staff = $cStaff->makeArray(fn(Staff $eStaff) => s("{name}, {role}", ['name' => encode($eStaff['supervisor']['name']), 'role' => encode($eStaff['role'])]));

		$last = array_pop($staff);

		return s("Encadrée par {value}.", ($staff === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $staff), 'last' => $last]));

	}

}
?>
