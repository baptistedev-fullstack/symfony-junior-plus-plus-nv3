<?php

namespace App\Ticket;

/**
 * Les règles de texte communes au titre, à la description et au commentaire : une seule définition de ce qui est
 * « vide » et de la façon d'écrire une limite.
 */
final class TicketText
{
    /**
     * Ce qui ne se voit pas : espaces, séparateurs, caractères de contrôle et de format (espace de largeur nulle,
     * ordre des octets), et les quelques lettres qui s'affichent comme du blanc (remplisseurs hangeul, Braille vide).
     */
    private const string INVISIBLE = '[\s\p{Z}\p{Cc}\p{Cf}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]';

    /**
     * Retire ce qui ne se voit pas aux deux bords. Un texte fait seulement de ces caractères devient « ».
     */
    public static function trim(string $text): string
    {
        return preg_replace('/^'.self::INVISIBLE.'+|'.self::INVISIBLE.'+$/u', '', $text) ?? $text;
    }

    /**
     * Une limite écrite pour une personne : « 5 000 », avec la même valeur que celle qui est contrôlée.
     */
    public static function limit(int $characters): string
    {
        return number_format($characters, 0, '', ' ');
    }

    /**
     * PostgreSQL n'enregistre ni l'octet NUL ni un texte qui n'est pas de l'UTF-8.
     */
    public static function isStorable(string $text): bool
    {
        return mb_check_encoding($text, 'UTF-8') && !str_contains($text, "\0");
    }
}
