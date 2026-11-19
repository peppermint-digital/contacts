<?php

namespace Peppermint\Contacts\Stores;

/**
 * Die Kontakte liegen bei einem anderen Produkt — dem HALTER des Stamms.
 *
 * Bis zum 19.11.2026 war das fest AI Brain (`store=brain`). Jetzt zieht der
 * Stamm in den Manager (#10097), und die anderen Produkte sollen nicht an
 * einem Namen haengen, sondern an „wer auch immer den Stamm haelt".
 *
 * Es ist derselbe Speicher wie {@see BrainContactStore}: dasselbe
 * Uebertragungsformat, dieselbe Absage statt altem Stand, derselbe Riegel vor
 * direkten Schreibzugriffen (er erkennt die Unterklasse). Anders ist nur der
 * Weg — ueber den Komm-Layer zu einem einstellbaren Halter statt ueber ein
 * Brain-Werkzeug — und der Name in den Meldungen.
 *
 * Eine eigene Klasse, obwohl sie nichts ueberschreibt: Wer im Fehlerbericht
 * `RemoteContactStore` liest, weiss, welcher Weg genommen wurde.
 */
class RemoteContactStore extends BrainContactStore {}
