#!/usr/bin/env node
/* eslint-disable import/no-extraneous-dependencies */

// This file is from wp-i18n tools

/**
 * External dependencies
 */
import gettextParser from 'gettext-parser'
import isEmpty from 'lodash/isEmpty.js'
import fs from 'fs'


const TAB = '    '
const NEWLINE = '\n'
const PLACEHOLDER = /%(?:\d+\$)?[ds]/g
const args = process.argv.slice(2)
const fileHeader = [
    '<?php',
    "if (!\\defined('ABSPATH')) {exit;}",
    '/* THIS IS A GENERATED FILE. DO NOT EDIT DIRECTLY. */',
    '$i18n_strings = array(',
].join(NEWLINE) + NEWLINE

const fileFooter = NEWLINE
    + [');', '/* THIS IS THE END OF THE GENERATED FILE */'].join(NEWLINE)
    + NEWLINE

/**
 * Escapes single quotes.
 *
 * @param {string} input The string to be escaped.
 * @return {string} The escaped string.
 */
function escapeSingleQuotes(input) {
    return input.replace(/'/g, "\\'")
}

/**
 * Returns the "translators:" comment line WordPress asks for above a text with placeholders, or an empty string.
 *
 * @param {Object} translation The translation to describe.
 * @return {string} The comment line, naming the source file so translators can look up what the placeholders stand for.
 */
function translatorsComment(translation) {
    const texts = `${translation.msgid} ${translation.msgid_plural ?? ''}`
    const placeholders = [...new Set(texts.match(PLACEHOLDER) ?? [])]
    if (placeholders.length === 0) {
        return ''
    }

    const source = (translation.comments?.reference ?? '').split(/\s/)[0].replace(/:\d+$/, '')

    return `${TAB}/* translators: ${placeholders.join(', ')}: filled in by the app, see ${source} */${NEWLINE}`
}

/**
 * Converts a translation parsed from the POT file to lines of WP PHP.
 *
 * @param {Object} translation The translation to convert.
 * @param {string} textdomain The text domain to use in the WordPress translation function call.
 * @param {string} context The context for the translation.
 * @return {string} Lines of PHP that match the translation.
 */
function convertTranslationToPHP(translation, textdomain, context = '') {
    let php = ''

    // The format of gettext-js matches the terminology in gettext itself.
    let original = translation.msgid

    if (original !== '') {
        original = escapeSingleQuotes(original)

        if (isEmpty(translation.msgid_plural)) {
            if (isEmpty(context)) {
                php += `${TAB}'${original}' => __('${original}', '${textdomain}')`
            } else {
                php
                    += `${TAB
                    }'${original}' => _x('${original}', '${translation.msgctxt}', '${textdomain}')`
            }
        } else {
            const plural = escapeSingleQuotes(translation.msgid_plural)

            if (isEmpty(context)) {
                php
                    += `${TAB
                    }'${original}' => _n_noop('${original}', '${plural}', '${textdomain}')`
            } else {
                php
                    += `${TAB
                    }'${original}' => _nx_noop('${original}',  '${plural}', '${translation.msgctxt}', '${textdomain}')`
            }
        }
    }

    return php === '' ? '' : translatorsComment(translation) + php
}

function convertPOTToPHP(potFile, phpFile, options) {
    const poContents = fs.readFileSync(potFile)
    const parsedPO = gettextParser.po.parse(poContents)

    let output = []

    for (const context of Object.keys(parsedPO.translations)) {
        const translations = parsedPO.translations[context]

        const newOutput = Object.values(translations)
            .map((translation) => convertTranslationToPHP(
                translation,
                options.textdomain,
                context,
            ))
            .filter((php) => php !== '')

        output = [...output, ...newOutput]
    }

    const fileOutput = fileHeader + output.join(`,${NEWLINE}${NEWLINE}`) + fileFooter

    fs.writeFileSync(phpFile, fileOutput)
}

convertPOTToPHP(args[0], args[1], {
    textdomain: args[2],
})
