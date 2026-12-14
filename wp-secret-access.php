<?php
/**
 * Plugin Name:       WP Secret Access
 * Plugin URI:        https://github.com/martinandersen84/wp-secret-access
 * Description:       Adds a secret question to registration and profile forms. Correct answers assign a specific User Role.
 * Version:           2.0.0
 * Author:            Martin Andersen
 * Author URI:        https://martinandersen.es
 * License:           GPL v2 or later
 * Text Domain:       wp-secret-access
 * Requires at least: 5.8
 * Requires PHP:      7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Automatic updates from the GitHub releases. Built on every request, cron
// included, so WordPress sees new versions and installs them by itself.
require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

PucFactory::buildUpdateChecker(
    'https://github.com/martinandersen84/wp-secret-access/',
    __FILE__,
    'wp-secret-access'
);

/**
 * Main Class for Secret Access logic.
 * Handles settings, frontend rendering, and role verification.
 */
class WPSA_Secret_Access {

    /** Name of the answer field in the registration and profile forms. */
    const FIELD = 'wp_secret_answer';

    /** Field name used up to 1.3.1, still accepted from cached forms. */
    const LEGACY_FIELD = 'ial_secret_answer';

    /** User meta with the answer each user typed. */
    const META = 'wpsa_answer';

    /** Settings page slug and settings group. */
    const PAGE  = 'wp-secret-access';
    const GROUP = 'wpsa_group';

    /** The plugin this one replaces (up to 1.3.1 it lived in this folder). */
    const LEGACY_PLUGIN = 'ial_secret_access/ial-secret-access.php';

    /**
     * Singleton instance.
     *
     * @var WPSA_Secret_Access|null
     */
    private static $instance = null;

    /**
     * Capabilities that open the back office. A role with any of them is never
     * offered in the settings nor granted: the answer is shared with customers,
     * so whoever learns it must get front-end access only.
     */
    const BLOCKED_CAPS = array(
        'edit_posts',
        'manage_options',
        'manage_woocommerce',
        'edit_shop_orders',
        'edit_users',
        'promote_users',
        'list_users',
        'delete_users',
        'create_users',
        'install_plugins',
        'activate_plugins',
        'edit_theme_options',
        'unfiltered_html',
    );

    /**
     * Users already handled in this request. A WooCommerce registration fires
     * both user_register and woocommerce_created_customer.
     *
     * @var array
     */
    private $registered = array();

    /**
     * Get the singleton instance.
     *
     * @return WPSA_Secret_Access
     */
    public static function get_instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor. Registers all necessary hooks.
     */
    private function __construct() {
        // 0. Data from IDEAA Lab Secret Access (ial_* names) and the old plugin.
        add_action( 'plugins_loaded', array( __CLASS__, 'maybe_migrate' ), 5 );
        add_action( 'admin_notices', array( $this, 'legacy_plugin_notice' ) );

        // 1. Admin Settings & UI
        add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );

        // Add "Settings" link to the plugins page
        $plugin_basename = plugin_basename( __FILE__ );
        add_filter( "plugin_action_links_{$plugin_basename}", array( $this, 'add_plugin_action_links' ) );

        // 2. Registration Forms (WP & WooCommerce)
        add_action( 'register_form', array( $this, 'render_field_on_registration' ) );
        add_action( 'woocommerce_register_form', array( $this, 'render_field_on_registration' ) );

        // 3. Handle Registration Save
        add_action( 'user_register', array( $this, 'handle_new_user_registration' ) );
        add_action( 'woocommerce_created_customer', array( $this, 'handle_new_user_registration' ) );

        // 4. User Profile (Backend WP)
        add_action( 'show_user_profile', array( $this, 'render_profile_field_backend' ) );
        add_action( 'edit_user_profile', array( $this, 'render_profile_field_backend' ) );
        add_action( 'personal_options_update', array( $this, 'handle_profile_update' ) );
        add_action( 'edit_user_profile_update', array( $this, 'handle_profile_update' ) );

        // 5. User Profile (Frontend WooCommerce)
        add_action( 'woocommerce_edit_account_form', array( $this, 'render_profile_field_frontend' ) );
        add_action( 'woocommerce_save_account_details', array( $this, 'handle_profile_update' ) );
    }

    /**
     * --------------------------------------------------------------------------
     * 0. MIGRATION FROM IDEAA LAB SECRET ACCESS
     * --------------------------------------------------------------------------
     */

    /**
     * Activation: copy the old data and switch off the plugin this one
     * replaces, so both never run at the same time.
     */
    public static function activate() {
        self::maybe_migrate();

        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( is_plugin_active( self::LEGACY_PLUGIN ) ) {
            deactivate_plugins( self::LEGACY_PLUGIN, true );
        }
    }

    /**
     * Copies the settings and the users' answers from the ial_* names used up
     * to 1.3.1 to the wpsa_* names, once. The old entries stay in the database
     * as a backup. Existing wpsa_* values are never overwritten.
     */
    public static function maybe_migrate() {
        if ( get_option( 'wpsa_db_version' ) ) {
            return;
        }

        // One request at a time; a lock older than five minutes is stale.
        $lock = (int) get_option( 'wpsa_migration_lock', 0 );
        if ( $lock && $lock > time() - 5 * MINUTE_IN_SECONDS ) {
            return;
        }
        update_option( 'wpsa_migration_lock', time(), false );

        foreach ( array( 'question', 'answers', 'role', 'case_sensitive' ) as $key ) {
            $old = get_option( 'ial_sa_' . $key, null );
            if ( null !== $old && null === get_option( 'wpsa_' . $key, null ) ) {
                add_option( 'wpsa_' . $key, $old );
            }
        }

        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
                'ial_secret_answer_input'
            )
        );
        foreach ( (array) $rows as $row ) {
            $user_id = (int) $row->user_id;
            if ( $user_id && ! metadata_exists( 'user', $user_id, self::META ) ) {
                // add_user_meta() unslashes its value: slash it to keep it as stored.
                add_user_meta( $user_id, self::META, wp_slash( $row->meta_value ), true );
            }
        }

        update_option( 'wpsa_db_version', '2', true );
        delete_option( 'wpsa_migration_lock' );
    }

    /**
     * Warns while the old plugin is still active next to this one.
     */
    public function legacy_plugin_notice() {
        if ( ! current_user_can( 'activate_plugins' ) ) {
            return;
        }
        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( is_plugin_active( self::LEGACY_PLUGIN ) ) {
            echo '<div class="notice notice-warning"><p>WP Secret Access replaces <strong>IDEAA Lab Secret Access</strong> (<code>ial_secret_access</code>). Deactivate and delete the old plugin: its settings are already copied.</p></div>';
        }
    }

    /**
     * --------------------------------------------------------------------------
     * 1. ADMIN SETTINGS & UI
     * --------------------------------------------------------------------------
     */

    /**
     * Adds the settings page to the Settings menu.
     */
    public function add_settings_page() {
        add_options_page(
            'Secret Access Settings',
            'Secret Access',
            'manage_options',
            self::PAGE,
            array( $this, 'render_settings_page' )
        );
    }

    /**
     * Adds a 'Settings' link to the plugin entry in the plugins list.
     *
     * @param array $links The existing plugin action links.
     * @return array Modified links.
     */
    public function add_plugin_action_links( $links ) {
        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url( admin_url( 'options-general.php?page=' . self::PAGE ) ),
            esc_html__( 'Settings', 'wp-secret-access' )
        );
        array_unshift( $links, $settings_link );
        return $links;
    }

    /**
     * Registers settings fields and sections.
     */
    public function register_settings() {
        register_setting( self::GROUP, 'wpsa_question', array( 'sanitize_callback' => 'sanitize_text_field' ) );
        register_setting( self::GROUP, 'wpsa_answers', array( 'sanitize_callback' => 'sanitize_text_field' ) );
        register_setting( self::GROUP, 'wpsa_role', array( 'sanitize_callback' => array( $this, 'sanitize_role' ) ) );
        register_setting( self::GROUP, 'wpsa_case_sensitive', array( 'sanitize_callback' => 'absint' ) );

        add_settings_section( 'wpsa_main', 'Configuration', null, self::PAGE );

        add_settings_field( 'wpsa_question', 'Secret Question', array( $this, 'field_question_cb' ), self::PAGE, 'wpsa_main' );
        add_settings_field( 'wpsa_answers', 'Correct Answers', array( $this, 'field_answers_cb' ), self::PAGE, 'wpsa_main' );
        add_settings_field( 'wpsa_case_sensitive', 'Case Sensitivity', array( $this, 'field_case_cb' ), self::PAGE, 'wpsa_main' );
        add_settings_field( 'wpsa_role', 'Target Role', array( $this, 'field_role_cb' ), self::PAGE, 'wpsa_main' );
    }

    // -- Callbacks for fields --

    public function field_question_cb() {
        $val = get_option( 'wpsa_question' );
        echo '<input type="text" name="wpsa_question" value="' . esc_attr( $val ) . '" class="regular-text" style="width: 100%; max-width: 400px;">';
    }

    public function field_answers_cb() {
        $val = get_option( 'wpsa_answers' );
        echo '<input type="text" name="wpsa_answers" value="' . esc_attr( $val ) . '" class="regular-text" style="width: 100%; max-width: 400px;">';
        echo '<p class="description">Separate multiple correct answers with commas (e.g., "Paris, Rome, London").</p>';
    }

    public function field_case_cb() {
        $val = get_option( 'wpsa_case_sensitive' );
        ?>
        <label>
            <input type="checkbox" name="wpsa_case_sensitive" value="1" <?php checked( 1, $val, true ); ?> />
            Enable strict case sensitivity (e.g., "Code" will not match "code").
        </label>
        <?php
    }

    public function field_role_cb() {
        global $wp_roles;
        $saved_role = get_option( 'wpsa_role' );

        echo '<select name="wpsa_role">';
        echo '<option value="">-- Select Role to Assign --</option>';

        foreach ( $wp_roles->roles as $role_slug => $role_details ) {
            // Security: only roles without back-office capabilities.
            if ( ! self::is_role_allowed( $role_slug ) ) {
                continue;
            }

            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr( $role_slug ),
                selected( $saved_role, $role_slug, false ),
                esc_html( $role_details['name'] )
            );
        }
        echo '</select>';
        echo '<p class="description">This role will be ADDED if the answer is correct, and REMOVED if the answer is incorrect or cleared. Roles with back-office capabilities (editing posts, orders, users or settings) are not listed and are never granted.</p>';

        if ( $saved_role && ! self::is_role_allowed( $saved_role ) ) {
            printf(
                '<p class="description" style="color:#b32d2e;">The saved role <code>%s</code> has back-office capabilities or no longer exists, so it is not being granted. Choose another role.</p>',
                esc_html( $saved_role )
            );
        }
    }

    /**
     * Sanitizes the target role: only existing roles without back-office
     * capabilities are stored.
     *
     * @param mixed $value Submitted role slug.
     * @return string
     */
    public function sanitize_role( $value ) {
        $value = sanitize_key( (string) $value );
        if ( '' === $value || self::is_role_allowed( $value ) ) {
            return $value;
        }
        add_settings_error( 'wpsa_role', 'wpsa_role_blocked', 'That role has back-office capabilities and cannot be granted with the secret question.' );
        return '';
    }

    /**
     * Whether a role may be granted with the secret answer.
     *
     * @param string $role_slug Role slug.
     * @return bool
     */
    public static function is_role_allowed( $role_slug ) {
        if ( '' === (string) $role_slug || 'administrator' === $role_slug ) {
            return false;
        }
        $role = get_role( $role_slug );
        if ( ! $role ) {
            return false;
        }
        foreach ( self::BLOCKED_CAPS as $cap ) {
            if ( ! empty( $role->capabilities[ $cap ] ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Renders the settings page HTML.
     */
    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap">
            <h1>Secret Access Settings</h1>
            <form action="options.php" method="POST">
                <?php
                settings_fields( self::GROUP );
                do_settings_sections( self::PAGE );
                submit_button();
                ?>
            </form>
        </div>
        <?php
    }

    /**
     * The answer sent with the form, or null when the form had no answer
     * field. Accepts the field name used up to 1.3.1 too.
     *
     * @return string|null
     */
    private static function posted_answer() {
        foreach ( array( self::FIELD, self::LEGACY_FIELD ) as $name ) {
            if ( isset( $_POST[ $name ] ) ) {
                return sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
            }
        }
        return null;
    }

    /**
     * --------------------------------------------------------------------------
     * 2. FRONTEND REGISTRATION
     * --------------------------------------------------------------------------
     */

    /**
     * Outputs the secret question field on registration forms.
     */
    public function render_field_on_registration() {
        $question = get_option( 'wpsa_question' );
        if ( ! $question ) return;
        $posted = self::posted_answer();
        ?>
        <p class="form-row wp-secret-access-row">
            <label for="<?php echo esc_attr( self::FIELD ); ?>"><?php echo esc_html( $question ); ?> <span class="optional">(Opcional)</span></label>
            <input type="text" name="<?php echo esc_attr( self::FIELD ); ?>" id="<?php echo esc_attr( self::FIELD ); ?>" class="input-text regular-text" value="<?php echo esc_attr( (string) $posted ); ?>" />
        </p>
        <?php
    }

    /**
     * --- 3. REGISTRATION LOGIC ---
     */

    /**
     * Handles role assignment upon new user registration.
     *
     * @param int $user_id The ID of the newly created user.
     */
    public function handle_new_user_registration( $user_id ) {
        $user_id = (int) $user_id;

        // Once per user and request: a wrong answer would otherwise count twice
        // towards the attempt limit on WooCommerce registrations.
        if ( isset( $this->registered[ $user_id ] ) ) {
            return;
        }
        $this->registered[ $user_id ] = true;

        $input_answer = self::posted_answer();

        // No field, or nothing typed at registration: leave the account as it is.
        if ( null === $input_answer || '' === trim( $input_answer ) ) {
            return;
        }

        // Keep what was typed, so the account form shows it and saving
        // that form later does not read an empty field and drop the role.
        update_user_meta( $user_id, self::META, $input_answer );

        $this->verify_and_manage_role( $user_id, $input_answer );
    }

    /**
     * --------------------------------------------------------------------------
     * 3. USER PROFILE (Backend & Frontend)
     * --------------------------------------------------------------------------
     */

    /**
     * Renders the secret question field in the WP Admin User Profile.
     *
     * @param WP_User $user The user object.
     */
    public function render_profile_field_backend( $user ) {
        $question = get_option( 'wpsa_question' );
        if ( ! $question ) return;

        // Retrieve the saved input so the user can see what they typed previously.
        $current_answer = get_user_meta( $user->ID, self::META, true );
        ?>
        <h3><?php esc_html_e( 'Área Secreta', 'wp-secret-access' ); ?></h3>
        <table class="form-table">
            <tr>
                <th><label for="<?php echo esc_attr( self::FIELD ); ?>"><?php echo esc_html( $question ); ?></label></th>
                <td>
                    <input type="text" name="<?php echo esc_attr( self::FIELD ); ?>" id="<?php echo esc_attr( self::FIELD ); ?>" value="<?php echo esc_attr( $current_answer ); ?>" class="regular-text" />
                    <p class="description"><?php esc_html_e( 'Introduce la respuesta correcta para obtener acceso. Si la eliminas, perderás el acceso.', 'wp-secret-access' ); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * Renders the secret question field in the WooCommerce My Account (Edit Account) tab.
     */
    public function render_profile_field_frontend() {
        $question = get_option( 'wpsa_question' );
        if ( ! $question ) return;

        $user_id = get_current_user_id();
        $current_answer = get_user_meta( $user_id, self::META, true );
        ?>
        <fieldset class="wp-secret-access-fieldset">
            <legend><?php esc_html_e( 'Área Secreta', 'wp-secret-access' ); ?></legend>
            <p class="form-row form-row-wide">
                <label for="<?php echo esc_attr( self::FIELD ); ?>"><?php echo esc_html( $question ); ?></label>
                <input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="<?php echo esc_attr( self::FIELD ); ?>" id="<?php echo esc_attr( self::FIELD ); ?>" value="<?php echo esc_attr( $current_answer ); ?>" />
                <span class="description" style="font-size: 0.9em; display:block; margin-top:5px; color:#666;">
                    <?php esc_html_e( 'Responde correctamente para desbloquear el contenido.', 'wp-secret-access' ); ?>
                </span>
            </p>
        </fieldset>
        <?php
    }

    /**
     * --- 6. SAVE PROFILE LOGIC (Common) ---
     */

    /**
     * Handles saving profile fields from both Backend and Frontend.
     *
     * @param int $user_id The user ID being updated.
     */
    public function handle_profile_update( $user_id ) {
        // Capability check.
        if ( ! current_user_can( 'edit_user', $user_id ) ) {
            return;
        }

        $input_answer = self::posted_answer();
        if ( null === $input_answer ) {
            return;
        }

        $stored_answer = (string) get_user_meta( $user_id, self::META, true );

        // An empty field with nothing stored means the user never typed an
        // answer here: the role came from registration before 1.2.1 or was
        // given by an admin. Saving the profile must not take it away.
        // Clearing an answer that was stored still removes access.
        if ( '' === trim( $input_answer ) && '' === trim( $stored_answer ) ) {
            return;
        }

        // 1. Save the input so the user can verify/edit later.
        update_user_meta( $user_id, self::META, $input_answer );

        // 2. Run verification logic to Add/Remove Role.
        $this->verify_and_manage_role( $user_id, $input_answer );
    }

    /**
     * --------------------------------------------------------------------------
     * 4. CORE LOGIC
     * --------------------------------------------------------------------------
     */

    /**
     * Verifies the answer against settings and toggles the user role.
     *
     * @param int    $user_id     The user ID.
     * @param string $user_answer The answer provided by the user.
     */
    private function verify_and_manage_role( $user_id, $user_answer ) {
        $answers_str       = get_option( 'wpsa_answers' ); // String: "A, B, C"
        $target_role       = get_option( 'wpsa_role' );
        $is_case_sensitive = (bool) get_option( 'wpsa_case_sensitive' );

        // If no configuration, exit early.
        if ( empty( $answers_str ) || empty( $target_role ) ) {
            return;
        }

        // Never grant (or touch) a role with back-office capabilities, even if
        // it was saved before 1.3.0 or got those capabilities later.
        if ( ! self::is_role_allowed( $target_role ) ) {
            return;
        }

        // Prepare valid answers array from CSV string. Drop empty entries: a
        // trailing or doubled comma would otherwise make an empty answer valid
        // and hand the role to everyone who registers.
        $valid_answers = array_filter(
            array_map( 'trim', explode( ',', $answers_str ) ),
            'strlen'
        );
        if ( empty( $valid_answers ) ) {
            return;
        }

        $user_answer_clean = trim( $user_answer );
        $is_correct        = false;

        // Throttle guessing: after 10 wrong answers in an hour, a correct one
        // no longer grants the role until the hour has passed.
        $fail_key = 'wpsa_fail_' . (int) $user_id;
        $failures = (int) get_transient( $fail_key );
        $locked   = $failures >= 10;

        // Compare input against valid answers.
        foreach ( $valid_answers as $valid ) {
            if ( $is_case_sensitive ) {
                // Strict comparison
                if ( strcmp( $user_answer_clean, $valid ) === 0 ) {
                    $is_correct = true;
                    break;
                }
            } else {
                // Case-insensitive comparison
                if ( strcasecmp( $user_answer_clean, $valid ) === 0 ) {
                    $is_correct = true;
                    break;
                }
            }
        }

        if ( ! $is_correct && '' !== $user_answer_clean ) {
            set_transient( $fail_key, $failures + 1, HOUR_IN_SECONDS );
        }

        // Apply Role Logic
        $user = new WP_User( $user_id );

        if ( $is_correct && $locked ) {
            return;
        }

        if ( $is_correct ) {
            // Correct Answer: Add Role (only if not already present).
            if ( ! in_array( $target_role, (array) $user->roles ) ) {
                $user->add_role( $target_role );
            }
        } else {
            // Incorrect or Empty Answer: Remove Role (if present).
            if ( in_array( $target_role, (array) $user->roles ) ) {
                $user->remove_role( $target_role );
            }
        }
    }
}

register_activation_hook( __FILE__, array( 'WPSA_Secret_Access', 'activate' ) );

// Instantiate the class.
WPSA_Secret_Access::get_instance();
