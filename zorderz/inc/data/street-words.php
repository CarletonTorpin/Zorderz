<?php
/**
 * How streets are written in countries outside the United States, language by language, for ZDZ_Contact_Text::addresses().
 * A business's own region adds to it (knowledge.yml addresses.street_first_words and .street_end_words).
 *
 *   lands    the countries that write this way
 *   behind   street words behind the name, the number first ("14 Example Road"), in any letters
 *   ending   ... that are everyday words, too: in small letters only where a line ends or a town follows
 *   words    ... that are a color, a shape, or a place as often: in small letters only behind "at" or in front of a town
 *   front    street words in front of the name ("14 rue Exemple", "Calle Ejemplo 14"), in any letters
 *   front_as ... that are everyday words, too: only with a name in capitals
 *   tail     what a street's name ends with as one word with it, the number last ("Beispielweg 14")
 *   last     ... and as a word of its own ("Alte Straße 5")
 *   at       what a street's name begins with where it has no street word ("Am Beispiel 14")
 *   none     everyday words that look like a street's name or stand where one would ("Stellplatz 14", "la calle mide 14 m")
 *
 * "front", "front_as", "tail", "last", and "at" are pieces of a pattern; the others are words in small letters without accents,
 * and "*tag" is every word that ends so.
 */
defined( 'ABSPATH' ) || exit;

return array(
	'en' => array(
		'lands'  => 'GB IE AU NZ ZA IN SG KE NG GH MT JM',
		'behind' => 'street st road rd avenue ave av lane ln crescent cres mews gardens gdns parade pde',
		'ending' => 'close cl terrace tce drive dr court ct place pl way highway hwy esplanade esp embankment bypass quay wharf croft grove gr',
		'words'  => 'walk rise green hill park vale view fold yard square sq',
		'none'   => 'bed bedroom storey year min',
	),
	'hi' => array(
		'lands'  => 'IN',
		'behind' => 'marg nagar gali chowk vihar salai',
	),
	'fr' => array(
		'lands'    => 'FR CA BE CH LU MC SN CI',
		'front'    => 'rue avenue av ave boulevard boul bd blvd bld chemin impasse quai',
		'front_as' => 'ch\. imp\. allée route cours place passage square sentier voie cité résidence montée côte rang',
		'none'     => 'est sont ont et ou en avec sans pour sur sous dans par au aux chez qui que quand tres plus large larges longue fermee barree bloquee pres devant derriere entre vers demain hier lundi mardi mercredi jeudi vendredi samedi dimanche matin soir code porte app appt apt bureau etage lampe piece table a',
	),
	'es' => array(
		'lands'    => 'ES MX AR CL CO PE UY EC BO PY CR PA GT DO',
		'front'    => 'c\/ calle avenida avda av carrer paseo plaza pza camino carretera ctra calz(?:ada)? carrera cra kr',
		'front_as' => 'cl\. diagonal transversal jirón jr\. ronda',
		'none'     => 'u o uno es esta estan hay mide miden tiene tienen va van con sin para por en al que cuando muy mas manana hoy ayer lunes martes miercoles jueves viernes sabado domingo cerrada cortada cerca frente entre dura cuesta total numero garaje antes despues',
	),
	'pt' => array(
		'lands'    => 'PT BR AO MZ',
		'front'    => 'rua r\. avenida av travessa tv\. praça praca',
		'front_as' => 'largo alameda estr(?:ada)? rodovia',
		'none'     => 'tem com sem para por em no na que muito mais amanha hoje ontem fechada mede segunda terca quarta quinta sexta',
	),
	'it' => array(
		'lands'    => 'IT CH SM',
		'front'    => 'via viale piazza vicolo',
		'front_as' => 'corso largo strada',
		'none'     => 'ha con senza per al alla che molto piu dura misura costa domani oggi ieri lunedi martedi mercoledi giovedi venerdi sabato domenica email mail posta fax telefono',
	),
	'de' => array(
		'lands'    => 'DE AT CH LI LU BE',
		'tail'     => 'stra(?:ß|ss)en?|str\.?|allee|gasse|weg|platz|damm|ufer|steig|pfad|chaussee|promenade',
		'last'     => 'Straße|Strasse|Str\.|Allee|Gasse|Weg|Platz|Damm|Ufer|Chaussee',
		'at'       => 'am|an der|an den|im|in der|in den|auf der|auf dem|auf den|zum|zur|unter den|vor dem|hinter der|hinter dem|beim|bei der',
		'none'     => 'der die das den dem des diese dieser eine einer jede jeder zur zum ganze ganzen stellplatz parkplatz arbeitsplatz sitzplatz stehplatz spielplatz steckplatz speicherplatz lagerplatz liegeplatz ruckweg hinweg heimweg umweg ausweg arbeitsweg fussweg radweg bahnsteig burgersteig dateipfad staudamm *tag mittwoch januar februar marz april mai juni juli august september oktober november dezember abend morgen *lager *regal *raum *zimmer haus gebaude buro flur kuche bad garten hof fenster tur tor wand decke boden eingang ausgang angebot auftrag katalog wert schnitt durchschnitt jahr monat stock geschoss erdgeschoss obergeschoss dachgeschoss kapitel punkt schritt paket karton schrank tisch set anfang ende telefon beispiel info mitte kasse einsatz dach mitnehmen',
	),
	'nl' => array(
		'lands' => 'NL BE SR',
		'tail'  => 'straat|la(?:an|nen)|plein|gracht|kade|dijk|singel|steeg|weg',
		'last'  => 'Straat|Plein',
		'none'  => 'de het een deze onderweg snelweg spoorweg omweg heenweg terugweg fietsweg',
	),
	'no' => array(   // Scandinavia and Finland
		'lands' => 'SE NO DK FI IS',
		'tail'  => 'gatan?|gate[nr]?|veien?|vej|gade|vägen?|väg|gränd|stræde|allé|plads|plass|torget?|torv|katu|kuja|polku',
		'last'  => 'Gata|Gate|Vei|Vej|Gade|Väg|Allé',
		'none'  => 'motorvag omvag riksvag motorvej omvej motorvei omvei',
	),
	'pl' => array(
		'lands'    => 'PL',
		'front'    => 'ulica ul\. aleja al\. plac pl\. osiedle os\.',
	),
	'else' => array(   // Hungary, Turkey, Lithuania, Latvia, Peru, Romania, the Czech Republic, Greece
		'lands'    => 'HU TR LT LV RO CZ SK GR',
		'front_as' => 'náměstí třída strada str\. bulevardul odos οδός leoforos',
		'last'     => 'utca|út|útja|tér|tere|Sokak|Sokağı|Sok\.|Caddesi|Cad\.|Bulvarı|gatvė|g\.|iela|ielā',
	),
	// the letters a British postal code begins with: in small letters "m1 1ae" is one, "x2 3in" is none
	'gb_areas' => 'ab al b ba bb bd bh bl bn br bs bt ca cb cf ch cm co cr ct cv cw da dd de dg dh dl dn dt dy e ec eh en ex fk fy g gl gu gy ha hd hg hp hr hs hu hx ig im ip iv je ka kt kw ky l la ld le ll ln ls lu m me mk ml n ne ng nn np nr nw ol ox pa pe ph pl po pr rg rh rm s sa se sg sk sl sm sn so sp sr ss st sw sy ta td tf tn tq tr ts tw ub w wa wc wd wf wn wr ws wv yo ze',
);
