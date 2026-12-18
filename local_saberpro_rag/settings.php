<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Admin settings + un solo enlace centralizado en Administracion del sitio >
 * Plugins > Plugins locales (pedido explicitamente por el usuario). Antes
 * habia 3 enlaces sueltos (documentos, agentes, marco) sin relacion visible
 * entre ellos - ahora todos entran por index.php, que muestra como se
 * interconectan por competencia y navega a cada seccion segun capacidad.
 *
 * @package    local_saberpro_rag
 * @copyright  2026 UNINCCA de Colombia
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_saberpro_rag', get_string('settings', 'local_saberpro_rag'));

    // Esta pagina es el formulario estandar de Moodle (sin las pestañas del
    // panel): un enlace de vuelta evita que quien entra desde la pestaña
    // "Configuracion" quede sin camino claro de regreso.
    $settings->add(new admin_setting_heading(
        'local_saberpro_rag/backtopanel',
        '',
        get_string('settings_backlink', 'local_saberpro_rag',
            (new moodle_url('/local/saberpro_rag/index.php'))->out(false))
    ));

    // Modo preview: las mismas pantallas con una interfaz minima, para presentar el funcionamiento (ver
    // classes/local/preview.php). Lo leen este plugin y mod_saberpro; apagado no cambia nada.
    $settings->add(new admin_setting_configcheckbox(
        'local_saberpro_rag/previewmode',
        get_string('previewmode', 'local_saberpro_rag'),
        get_string('previewmode_desc', 'local_saberpro_rag'),
        0
    ));

    // Diseno INCConnection Plus: las mismas pantallas con el sistema de diseno de plus.incconnection.edu.co (ver
    // classes/local/preview.php). Tiene prioridad sobre el modo preview; apagado no cambia nada.
    $settings->add(new admin_setting_configcheckbox(
        'local_saberpro_rag/plusmode',
        get_string('plusmode', 'local_saberpro_rag'),
        get_string('plusmode_desc', 'local_saberpro_rag'),
        0
    ));

    $settings->add(new \local_saberpro_rag\admin\admin_setting_encryptedpassword(
        'local_saberpro_rag/geminiapikey',
        get_string('geminiapikey', 'local_saberpro_rag'),
        get_string('geminiapikey_desc', 'local_saberpro_rag'),
        ''
    ));

    $settings->add(new \local_saberpro_rag\admin\admin_setting_encryptedpassword(
        'local_saberpro_rag/geminiapikeysecondary',
        get_string('geminiapikeysecondary', 'local_saberpro_rag'),
        get_string('geminiapikeysecondary_desc', 'local_saberpro_rag'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_saberpro_rag/supabaseurl',
        get_string('supabaseurl', 'local_saberpro_rag'),
        get_string('supabaseurl_desc', 'local_saberpro_rag'),
        '',
        PARAM_URL
    ));

    $settings->add(new \local_saberpro_rag\admin\admin_setting_encryptedpassword(
        'local_saberpro_rag/supabaseservicekey',
        get_string('supabaseservicekey', 'local_saberpro_rag'),
        get_string('supabaseservicekey_desc', 'local_saberpro_rag'),
        ''
    ));

    // Verificacion de claves con IA: una llamada extra por paquete que resuelve las preguntas sin ver la clave.
    $settings->add(new admin_setting_configselect(
        'local_saberpro_rag/verifyclaves',
        get_string('verifyclaves', 'local_saberpro_rag'),
        get_string('verifyclaves_desc', 'local_saberpro_rag'),
        'pro',
        [
            'off' => get_string('verifyclaves_off', 'local_saberpro_rag'),
            'pro' => get_string('verifyclaves_pro', 'local_saberpro_rag'),
            'all' => get_string('verifyclaves_all', 'local_saberpro_rag'),
        ]
    ));

    // Ingesta de documentos: el ritmo, los topes y el tamano de fragmento se editan en la tarjeta "Motor de ingesta" de la
    // pestana Documentos; estos son los ajustes finos, con un defecto que sirve para casi todo.
    $settings->add(new admin_setting_heading(
        'local_saberpro_rag/ingestheading',
        get_string('ingest_adv_heading', 'local_saberpro_rag'),
        get_string('ingest_adv_heading_desc', 'local_saberpro_rag')
    ));
    foreach (['ingest_unit_seconds', 'ingest_maxattempts', 'ingest_maxmb', 'ingest_aipages'] as $ingestsetting) {
        $settings->add(new admin_setting_configtext(
            'local_saberpro_rag/' . $ingestsetting,
            get_string($ingestsetting, 'local_saberpro_rag'),
            get_string($ingestsetting . '_desc', 'local_saberpro_rag'),
            \local_saberpro_rag\local\ingest_config::DEFAULTS[$ingestsetting],
            PARAM_INT
        ));
    }

    // Gobernanza: cuanto tiempo se guarda el registro de auditoria (la tarea audit_cleanup borra lo mas viejo).
    $settings->add(new admin_setting_heading(
        'local_saberpro_rag/govheading',
        get_string('gov_settings_heading', 'local_saberpro_rag'),
        get_string('gov_settings_heading_desc', 'local_saberpro_rag')
    ));
    $settings->add(new admin_setting_configtext(
        'local_saberpro_rag/auditretention',
        get_string('auditretention', 'local_saberpro_rag'),
        get_string('auditretention_desc', 'local_saberpro_rag'),
        365,
        PARAM_INT
    ));

    $ADMIN->add('localplugins', $settings);
}

// Registrado FUERA del if ($hassiteconfig): el panel se debe poder delegar a
// alguien con managecontent/manageagents/managemarco sin ser site admin
// completo (pedido explicito desde el inicio: "no todos los profesores
// deben poder alimentar el RAG", lo que implica que alguien que NO sea site
// admin si debe poder llegar aqui si se le delega una de esas capacidades).
// admin_externalpage::check_access() ya filtra por capacidad individual -
// aqui basta con pedir "al menos una de las 3" (semantica OR confirmada en
// lib/adminlib.php).
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_dashboard',
    get_string('pluginname', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/index.php'),
    [
        'local/saberpro_rag:managecontent',
        'local/saberpro_rag:manageagents',
        'local/saberpro_rag:managemarco',
        'local/saberpro_rag:managebank',
        'local/saberpro_rag:managegovernance',
    ]
));

// manage_assets.php/manage_agents.php/manage_marco.php cada uno llama a su
// propio admin_externalpage_setup() - necesitan seguir registrados en el
// arbol para que esa llamada no falle (sectionerror), aunque ya no aparezcan
// como entradas sueltas en la barra lateral (hidden=true). Se navega a ellos
// desde index.php o desde el enlace "Subir documento" dentro de
// manage_assets.php, no desde el menu. upload_asset.php reutiliza el mismo
// section 'local_saberpro_rag_manageassets' (misma capacidad, misma area),
// no tiene uno propio.
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_manageassets',
    get_string('manageassets', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/manage_assets.php'),
    'local/saberpro_rag:managecontent',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_manageagents',
    get_string('manageagents', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/manage_agents.php'),
    'local/saberpro_rag:manageagents',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_managemarco',
    get_string('managemarco', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/manage_marco.php'),
    'local/saberpro_rag:managemarco',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_managedistractors',
    get_string('managedistractors', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/manage_distractor_tipos.php'),
    'local/saberpro_rag:managemarco',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_paquete',
    get_string('pkg_title', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/instalar_paquete.php'),
    'moodle/site:config',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_governance',
    get_string('nav_governance', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/governance.php'),
    'local/saberpro_rag:managegovernance',
    true
));
$ADMIN->add('localplugins', new admin_externalpage(
    'local_saberpro_rag_managebank',
    get_string('managebank', 'local_saberpro_rag'),
    new moodle_url('/local/saberpro_rag/manage_bank.php'),
    'local/saberpro_rag:managebank',
    true
));
