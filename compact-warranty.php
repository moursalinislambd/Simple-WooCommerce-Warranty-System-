<?php
/**
 * Plugin Name: Simple WooCommerce Warranty System
 * Plugin URI: https://onexusdev.xyz
 * Description: Lightweight and powerful warranty management system for WooCommerce. Automatically manage product warranties, verify warranty status, handle customer claims, and track everything from a clean dashboard.
 * Version: 1.0.0
 * Author: OnexusDev X Moursalin islam
 * Author URI: https://x.com/moursalinislamb
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: swws
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * Tested up to: 6.4
 * Requires Plugins: woocommerce
 * 
 * WooCommerce Warranty System
 * Copyright (c) 2016-2026 OnexusDev
 * 
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 2 of the License, or
 * any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

if (!defined('ABSPATH')) exit;

class SimpleWarrantySystem {
    
    private static $instance = null;
    private $warranty_table;
    private $claims_table;
    
    public static function instance() {
        if (is_null(self::$instance)) self::$instance = new self();
        return self::$instance;
    }
    
    private function __construct() {
        global $wpdb;
        $this->warranty_table = $wpdb->prefix . 'swws_warranties';
        $this->claims_table = $wpdb->prefix . 'swws_claims';
        
        register_activation_hook(__FILE__, [$this, 'activate']);
        add_action('plugins_loaded', [$this, 'check_tables']);
        
        // Admin Menus
        add_action('admin_menu', [$this, 'admin_menu']);
        
        // Product Fields
        add_action('woocommerce_product_options_general_product_data', [$this, 'product_fields']);
        add_action('woocommerce_process_product_meta', [$this, 'save_product_fields']);
        
        // Show warranty on product page
        add_action('woocommerce_single_product_summary', [$this, 'show_product_warranty'], 25);
        
        // Order
        add_action('woocommerce_order_status_completed', [$this, 'register_from_order']);
        
        // My Account
        add_action('woocommerce_account_menu_items', [$this, 'account_menu']);
        add_action('init', [$this, 'add_endpoints']);
        add_action('woocommerce_account_warranties_endpoint', [$this, 'account_warranties']);
        
        // AJAX
        add_action('wp_ajax_verify_warranty', [$this, 'ajax_verify']);
        add_action('wp_ajax_nopriv_verify_warranty', [$this, 'ajax_verify']);
        add_action('wp_ajax_search_warranties', [$this, 'ajax_search']);
        add_action('wp_ajax_nopriv_search_warranties', [$this, 'ajax_search']);
        add_action('wp_ajax_submit_claim', [$this, 'ajax_submit_claim']);
        add_action('wp_ajax_update_claim_status', [$this, 'ajax_update_claim_status']);
        
        // Admin Actions
        add_action('admin_post_export_warranties', [$this, 'export_warranties']);
        add_action('admin_post_export_claims', [$this, 'export_claims']);
        add_action('admin_post_save_warranty', [$this, 'save_warranty']);
        add_action('admin_post_delete_warranty', [$this, 'delete_warranty']);
        
        // Shortcodes
        add_shortcode('warranty_verification', [$this, 'verification_shortcode']);
        add_shortcode('product_warranty', [$this, 'product_warranty_shortcode']);
        
        // Frontend Assets
        add_action('wp_enqueue_scripts', [$this, 'frontend_assets']);
    }
    
    public function activate() {
        $this->create_tables();
        $this->create_pages();
        flush_rewrite_rules();
    }
    
    private function create_tables() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        
        $warranty_sql = "CREATE TABLE IF NOT EXISTS {$this->warranty_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            warranty_number varchar(50) NOT NULL,
            order_id int(11),
            product_id int(11),
            user_id int(11),
            customer_name varchar(100),
            customer_email varchar(100),
            customer_phone varchar(20),
            purchase_date date,
            expiry_date date,
            status varchar(20) DEFAULT 'active',
            registered_date datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY warranty_number (warranty_number)
        ) $charset;";
        
        $claims_sql = "CREATE TABLE IF NOT EXISTS {$this->claims_table} (
            id int(11) NOT NULL AUTO_INCREMENT,
            claim_number varchar(50) NOT NULL,
            warranty_id int(11),
            user_id int(11),
            customer_name varchar(100),
            customer_email varchar(100),
            claim_type varchar(50),
            description text,
            status varchar(20) DEFAULT 'pending',
            admin_notes text,
            submitted_date datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY claim_number (claim_number)
        ) $charset;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($warranty_sql);
        dbDelta($claims_sql);
    }
    
    private function create_pages() {
        if (!get_page_by_path('warranty-verification')) {
            wp_insert_post([
                'post_title' => 'Warranty Verification',
                'post_content' => '[warranty_verification]',
                'post_status' => 'publish',
                'post_type' => 'page',
                'post_name' => 'warranty-verification'
            ]);
        }
    }
    
    // Show compact warranty on product page
    public function show_product_warranty() {
        global $product;
        if (!$product) return;
        
        $enable = get_post_meta($product->get_id(), '_enable_warranty', true);
        $months = get_post_meta($product->get_id(), '_warranty_months', true);
        
        if ($enable === 'yes' && $months > 0) {
            echo $this->get_warranty_badge($months);
        }
    }
    
    // Compact warranty badge
    private function get_warranty_badge($months) {
        return '
        <div class="swws-warranty-badge">
            <span class="swws-icon">🔧</span>
            <span class="swws-text">' .  $months . ' Month Warranty</span>
        </div>';
    }
    
    // Shortcode: [product_warranty]
    public function product_warranty_shortcode($atts) {
        $atts = shortcode_atts([
            'product_id' => 0,
            'text' => 'We offer a %s -month warranty on this product.',
            'class' => ''
        ], $atts);
        
        if (!$atts['product_id'] && is_singular('product')) {
            global $product;
            $atts['product_id'] = $product->get_id();
        }
        
        if (!$atts['product_id']) return '';
        
        $enable = get_post_meta($atts['product_id'], '_enable_warranty', true);
        $months = get_post_meta($atts['product_id'], '_warranty_months', true);
        
        if ($enable !== 'yes' || !$months) return '';
        
        $text = str_replace('%s', $months, $atts['text']);
        
        return '
        <div class="swws-warranty-badge ' . esc_attr($atts['class']) . '">
            <span class="swws-icon">🔧</span>
            <span class="swws-text">' . esc_html($text) . '</span>
        </div>';
    }
    
    // Shortcode: [warranty_verification]
    public function verification_shortcode($atts) {
        ob_start();
        ?>
        <div class="swws-verification">
            <div class="swws-tabs">
                <button class="swws-tab active" onclick="swwsShowTab('number')">By Number</button>
                <button class="swws-tab" onclick="swwsShowTab('email')">By Email</button>
                <button class="swws-tab" onclick="swwsShowTab('phone')">By Phone</button>
            </div>
            
            <div id="swws-tab-number" class="swws-tab-content">
                <input type="text" id="swws_number" class="swws-input" placeholder="Enter warranty number">
                <button onclick="swwsVerify()" class="swws-btn">Verify</button>
            </div>
            
            <div id="swws-tab-email" class="swws-tab-content" style="display:none;">
                <input type="email" id="swws_email" class="swws-input" placeholder="Enter email">
                <button onclick="swwsSearch('email')" class="swws-btn">Search</button>
            </div>
            
            <div id="swws-tab-phone" class="swws-tab-content" style="display:none;">
                <input type="text" id="swws_phone" class="swws-input" placeholder="Enter phone">
                <button onclick="swwsSearch('phone')" class="swws-btn">Search</button>
            </div>
            
            <div id="swws-spinner" class="swws-spinner"></div>
            <div id="swws-result" class="swws-result"></div>
        </div>
        
        <script>
        function swwsShowTab(tab) {
            document.querySelectorAll('.swws-tab').forEach(t => t.classList.remove('active'));
            document.querySelectorAll('.swws-tab-content').forEach(c => c.style.display = 'none');
            
            if(tab === 'number') {
                document.querySelector('.swws-tab:nth-child(1)').classList.add('active');
                document.getElementById('swws-tab-number').style.display = 'block';
            } else if(tab === 'email') {
                document.querySelector('.swws-tab:nth-child(2)').classList.add('active');
                document.getElementById('swws-tab-email').style.display = 'block';
            } else {
                document.querySelector('.swws-tab:nth-child(3)').classList.add('active');
                document.getElementById('swws-tab-phone').style.display = 'block';
            }
        }
        
        function swwsVerify() {
            let num = document.getElementById('swws_number').value;
            if(!num) { alert('Enter number'); return; }
            
            document.getElementById('swws-spinner').style.display = 'block';
            document.getElementById('swws-result').style.display = 'none';
            
            let fd = new FormData();
            fd.append('action', 'verify_warranty');
            fd.append('warranty_number', num);
            fd.append('nonce', '<?php echo wp_create_nonce('verify_ajax'); ?>');
            
            fetch('<?php echo admin_url('admin-ajax.php'); ?>', {method: 'POST', body: fd})
            .then(r => r.json())
            .then(d => {
                document.getElementById('swws-spinner').style.display = 'none';
                document.getElementById('swws-result').style.display = 'block';
                
                if(d.success) {
                    let status = d.data.status === 'active' ? '✅ Active' : '❌ Expired';
                    document.getElementById('swws-result').innerHTML = `
                        <div class="swws-success">
                            <strong>${status}</strong><br>
                            Warranty: ${d.data.warranty_number}<br>
                            Product: ${d.data.product_name}<br>
                            Expires: ${d.data.expiry_date}
                        </div>
                    `;
                } else {
                    document.getElementById('swws-result').innerHTML = `<div class="swws-error">❌ ${d.data.message}</div>`;
                }
            });
        }
        
        function swwsSearch(type) {
            let val = document.getElementById('swws_' + type).value;
            if(!val) { alert('Enter ' + type); return; }
            
            document.getElementById('swws-spinner').style.display = 'block';
            document.getElementById('swws-result').style.display = 'none';
            
            let fd = new FormData();
            fd.append('action', 'search_warranties');
            fd.append('search_type', type);
            fd.append('search_value', val);
            fd.append('nonce', '<?php echo wp_create_nonce('verify_ajax'); ?>');
            
            fetch('<?php echo admin_url('admin-ajax.php'); ?>', {method: 'POST', body: fd})
            .then(r => r.json())
            .then(d => {
                document.getElementById('swws-spinner').style.display = 'none';
                document.getElementById('swws-result').style.display = 'block';
                
                if(d.success) {
                    let html = '<div class="swws-success">';
                    d.data.forEach(w => {
                        html += `<p><strong>${w.warranty_number}</strong> - ${w.product_name}<br>Expires: ${w.expiry_date}</p>`;
                    });
                    html += '</div>';
                    document.getElementById('swws-result').innerHTML = html;
                } else {
                    document.getElementById('swws-result').innerHTML = `<div class="swws-error">❌ ${d.data.message}</div>`;
                }
            });
        }
        </script>
        <?php
        return ob_get_clean();
    }
    
    // My Account
    public function account_menu($items) {
        $items['warranties'] = 'My Warranties';
        return $items;
    }
    
    public function add_endpoints() {
        add_rewrite_endpoint('warranties', EP_ROOT | EP_PAGES);
    }
    
    public function account_warranties() {
        global $wpdb;
        $user = wp_get_current_user();
        
        // Handle claim submission
        if (isset($_POST['submit_claim'])) {
            $this->handle_claim_submission();
        }
        
        $warranties = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->warranty_table} 
            WHERE user_id = %d OR customer_email = %s 
            ORDER BY expiry_date DESC",
            $user->ID, $user->user_email
        ));
        
        if (empty($warranties)) {
            echo '<p>No warranties found.</p>';
            return;
        }
        
        echo '<div class="swws-dashboard">';
        
        foreach ($warranties as $w) {
            $product = wc_get_product($w->product_id);
            $today = date('Y-m-d');
            $status = ($today <= $w->expiry_date) ? 'active' : 'expired';
            
            $claims = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->claims_table} WHERE warranty_id = %d ORDER BY submitted_date DESC",
                $w->id
            ));
            
            ?>
            <div class="swws-card <?php echo $status; ?>">
                <div class="swws-card-header">
                    <strong><?php echo $product ? $product->get_name() : 'Product'; ?></strong>
                    <span class="swws-badge <?php echo $status; ?>"><?php echo ucfirst($status); ?></span>
                </div>
                
                <div class="swws-card-body">
                    <p>🔧 <?php echo $w->warranty_number; ?></p>
                    <p>📅 Expires: <?php echo date_i18n(get_option('date_format'), strtotime($w->expiry_date)); ?></p>
                    
                    <?php if ($status == 'active'): ?>
                        <button onclick="swwsShowClaimForm('<?php echo $w->warranty_number; ?>')" class="swws-btn-small">File Claim</button>
                    <?php endif; ?>
                </div>
                
                <?php if (!empty($claims)): ?>
                    <div class="swws-claims">
                        <?php foreach ($claims as $claim): ?>
                            <div class="swws-claim-item">
                                <strong>Claim #<?php echo $claim->claim_number; ?></strong> - <?php echo ucfirst($claim->status); ?><br>
                                <small><?php echo substr($claim->description, 0, 50); ?>...</small>
                                <?php if ($claim->admin_notes): ?>
                                    <div class="swws-admin-note">📝 <?php echo $claim->admin_notes; ?></div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php
        }
        
        echo '</div>';
        
        // Claim Modal
        ?>
        <div id="swws-modal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:9999;">
            <div style="background:#fff;width:90%;max-width:400px;margin:50px auto;padding:20px;border-radius:5px;">
                <h3 id="swws-modal-title">File a Claim</h3>
                <form id="swws-claim-form">
                    <input type="hidden" id="swws-claim-warranty">
                    
                    <select id="swws-claim-type" style="width:100%;margin-bottom:10px;padding:8px;" required>
                        <option value="">Select Type</option>
                        <option value="defect">Defect</option>
                        <option value="damage">Damage</option>
                        <option value="other">Other</option>
                    </select>
                    
                    <textarea id="swws-claim-desc" rows="3" style="width:100%;margin-bottom:10px;padding:8px;" placeholder="Description" required></textarea>
                    
                    <button type="submit" class="swws-btn" style="width:48%;">Submit</button>
                    <button type="button" onclick="swwsCloseModal()" class="swws-btn" style="width:48%;background:#666;">Cancel</button>
                </form>
                <div id="swws-claim-message"></div>
            </div>
        </div>
        
        <script>
        function swwsShowClaimForm(warranty) {
            document.getElementById('swws-claim-warranty').value = warranty;
            document.getElementById('swws-modal').style.display = 'block';
        }
        
        function swwsCloseModal() {
            document.getElementById('swws-modal').style.display = 'none';
        }
        
        document.getElementById('swws-claim-form')?.addEventListener('submit', function(e) {
            e.preventDefault();
            
            let fd = new FormData();
            fd.append('action', 'submit_claim');
            fd.append('warranty_number', document.getElementById('swws-claim-warranty').value);
            fd.append('claim_type', document.getElementById('swws-claim-type').value);
            fd.append('description', document.getElementById('swws-claim-desc').value);
            fd.append('nonce', '<?php echo wp_create_nonce('claim_ajax'); ?>');
            
            document.getElementById('swws-claim-message').innerHTML = '<div class="swws-spinner"></div>';
            
            fetch('<?php echo admin_url('admin-ajax.php'); ?>', {method: 'POST', body: fd})
            .then(r => r.json())
            .then(d => {
                if(d.success) {
                    document.getElementById('swws-claim-message').innerHTML = '<div class="swws-success">✅ Claim submitted</div>';
                    setTimeout(() => { swwsCloseModal(); location.reload(); }, 1500);
                } else {
                    document.getElementById('swws-claim-message').innerHTML = '<div class="swws-error">❌ ' + d.data.message + '</div>';
                }
            });
        });
        </script>
        <?php
    }
    
    // AJAX Handlers
    public function ajax_verify() {
        check_ajax_referer('verify_ajax', 'nonce');
        
        $number = sanitize_text_field($_POST['warranty_number']);
        
        global $wpdb;
        $warranty = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->warranty_table} WHERE warranty_number = %s", $number));
        
        if (!$warranty) {
            wp_send_json_error(['message' => 'Not found']);
        }
        
        $product = wc_get_product($warranty->product_id);
        $today = date('Y-m-d');
        $status = ($today <= $warranty->expiry_date) ? 'active' : 'expired';
        
        wp_send_json_success([
            'warranty_number' => $warranty->warranty_number,
            'product_name' => $product ? $product->get_name() : 'N/A',
            'expiry_date' => $warranty->expiry_date,
            'status' => $status
        ]);
    }
    
    public function ajax_search() {
        check_ajax_referer('verify_ajax', 'nonce');
        
        $type = $_POST['search_type'];
        $value = sanitize_text_field($_POST['search_value']);
        $column = ($type == 'email') ? 'customer_email' : 'customer_phone';
        
        global $wpdb;
        $warranties = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->warranty_table} WHERE $column = %s", $value));
        
        if (empty($warranties)) {
            wp_send_json_error(['message' => 'No warranties found']);
        }
        
        $results = [];
        foreach ($warranties as $w) {
            $product = wc_get_product($w->product_id);
            $results[] = [
                'warranty_number' => $w->warranty_number,
                'product_name' => $product ? $product->get_name() : 'N/A',
                'expiry_date' => $w->expiry_date,
                'status' => ($w->expiry_date >= date('Y-m-d')) ? 'active' : 'expired'
            ];
        }
        
        wp_send_json_success($results);
    }
    
    public function ajax_submit_claim() {
        check_ajax_referer('claim_ajax', 'nonce');
        
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Login required']);
        }
        
        global $wpdb;
        $user = wp_get_current_user();
        
        $warranty_number = sanitize_text_field($_POST['warranty_number']);
        
        $warranty = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->warranty_table} WHERE warranty_number = %s",
            $warranty_number
        ));
        
        if (!$warranty) {
            wp_send_json_error(['message' => 'Warranty not found']);
        }
        
        if ($warranty->expiry_date < date('Y-m-d')) {
            wp_send_json_error(['message' => 'Warranty expired']);
        }
        
        $claim_number = 'CLM-' . time() . '-' . $warranty->id;
        
        $result = $wpdb->insert($this->claims_table, [
            'claim_number' => $claim_number,
            'warranty_id' => $warranty->id,
            'user_id' => $user->ID,
            'customer_name' => $user->display_name,
            'customer_email' => $user->user_email,
            'claim_type' => sanitize_text_field($_POST['claim_type']),
            'description' => sanitize_textarea_field($_POST['description']),
            'status' => 'pending'
        ]);
        
        if ($result) {
            wp_mail(get_option('admin_email'), 'New Claim', "Claim #{$claim_number} submitted");
            wp_send_json_success(['message' => 'Claim submitted']);
        } else {
            wp_send_json_error(['message' => 'Error submitting claim']);
        }
    }
    
    // Admin Menu
    public function admin_menu() {
        add_menu_page('Warranties', 'Warranties', 'manage_woocommerce', 'swws-warranties', [$this, 'warranties_page'], 'dashicons-shield-alt', 56);
        add_submenu_page('swws-warranties', 'All Warranties', 'All Warranties', 'manage_woocommerce', 'swws-warranties', [$this, 'warranties_page']);
        add_submenu_page('swws-warranties', 'Claims', 'Claims', 'manage_woocommerce', 'swws-claims', [$this, 'claims_page']);
        add_submenu_page('swws-warranties', 'Add Warranty', 'Add Warranty', 'manage_woocommerce', 'swws-add-warranty', [$this, 'add_warranty_page']);
    }
    
    public function warranties_page() {
        global $wpdb;
        $action = $_GET['action'] ?? 'list';
        $id = intval($_GET['id'] ?? 0);
        
        if ($action === 'edit' && $id) {
            $warranty = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->warranty_table} WHERE id = %d", $id));
            $this->edit_warranty_form($warranty);
        } elseif ($action === 'view' && $id) {
            $warranty = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->warranty_table} WHERE id = %d", $id));
            $this->view_warranty($warranty);
        } else {
            $this->list_warranties();
        }
    }
    
    private function list_warranties() {
        global $wpdb;
        $search = $_GET['s'] ?? '';
        $where = $search ? $wpdb->prepare("WHERE warranty_number LIKE %s OR customer_name LIKE %s OR customer_email LIKE %s", "%$search%", "%$search%", "%$search%") : '';
        
        $warranties = $wpdb->get_results("SELECT * FROM {$this->warranty_table} $where ORDER BY id DESC");
        ?>
        <div class="wrap">
            <h1>Warranties 
                <a href="?page=swws-add-warranty" class="page-title-action">Add New</a>
                <a href="<?php echo admin_url('admin-post.php?action=export_warranties'); ?>" class="page-title-action">Export CSV</a>
            </h1>
            
            <form method="get">
                <input type="hidden" name="page" value="swws-warranties">
                <p class="search-box">
                    <input type="text" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Search...">
                    <button type="submit" class="button">Search</button>
                </p>
            </form>
            
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Warranty #</th>
                        <th>Customer</th>
                        <th>Product</th>
                        <th>Expiry</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($warranties as $w): 
                        $product = wc_get_product($w->product_id);
                        $status = (date('Y-m-d') <= $w->expiry_date) ? 'active' : 'expired';
                    ?>
                    <tr>
                        <td><?php echo $w->id; ?></td>
                        <td><?php echo $w->warranty_number; ?></td>
                        <td><?php echo $w->customer_name; ?></td>
                        <td><?php echo $product ? $product->get_name() : 'N/A'; ?></td>
                        <td><?php echo $w->expiry_date; ?></td>
                        <td><span style="color: <?php echo $status == 'active' ? 'green' : 'red'; ?>;">●</span> <?php echo ucfirst($status); ?></td>
                        <td>
                            <a href="?page=swws-warranties&action=edit&id=<?php echo $w->id; ?>">Edit</a> | 
                            <a href="<?php echo wp_nonce_url(admin_url('admin-post.php?action=delete_warranty&id=' . $w->id), 'delete_warranty'); ?>" onclick="return confirm('Sure?')">Delete</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
    
    public function claims_page() {
        global $wpdb;
        
        if (isset($_POST['update_claim'])) {
            $this->update_claim_status();
        }
        
        $claims = $wpdb->get_results("SELECT * FROM {$this->claims_table} ORDER BY submitted_date DESC");
        ?>
        <div class="wrap">
            <h1>Claims <a href="<?php echo admin_url('admin-post.php?action=export_claims'); ?>" class="page-title-action">Export CSV</a></h1>
            
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Claim #</th>
                        <th>Warranty</th>
                        <th>Customer</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Submitted</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($claims as $claim): 
                        $warranty = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->warranty_table} WHERE id = %d", $claim->warranty_id));
                    ?>
                    <tr>
                        <td><?php echo $claim->claim_number; ?></td>
                        <td><?php echo $warranty ? $warranty->warranty_number : 'N/A'; ?></td>
                        <td><?php echo $claim->customer_name; ?></td>
                        <td><?php echo ucfirst($claim->claim_type); ?></td>
                        <td><?php echo ucfirst($claim->status); ?></td>
                        <td><?php echo date_i18n(get_option('date_format'), strtotime($claim->submitted_date)); ?></td>
                        <td>
                            <button onclick="showClaimDetails(<?php echo htmlspecialchars(json_encode($claim)); ?>)" class="button">View</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        
        <div id="claimAdminModal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.5);z-index:9999;">
            <div style="background:#fff;width:500px;margin:100px auto;padding:20px;border-radius:5px;">
                <div id="claimDetails"></div>
                <button onclick="document.getElementById('claimAdminModal').style.display='none'" class="button">Close</button>
            </div>
        </div>
        
        <script>
        function showClaimDetails(claim) {
            let html = `
                <h3>Claim #${claim.claim_number}</h3>
                <p><strong>Customer:</strong> ${claim.customer_name}</p>
                <p><strong>Type:</strong> ${claim.claim_type}</p>
                <p><strong>Description:</strong> ${claim.description}</p>
                <form method="post">
                    <input type="hidden" name="claim_id" value="${claim.id}">
                    <select name="claim_status" style="width:100%;margin:10px 0;">
                        <option value="pending" ${claim.status=='pending'?'selected':''}>Pending</option>
                        <option value="processing" ${claim.status=='processing'?'selected':''}>Processing</option>
                        <option value="approved" ${claim.status=='approved'?'selected':''}>Approved</option>
                        <option value="rejected" ${claim.status=='rejected'?'selected':''}>Rejected</option>
                        <option value="completed" ${claim.status=='completed'?'selected':''}>Completed</option>
                    </select>
                    <textarea name="admin_notes" placeholder="Admin Notes" style="width:100%;margin:10px 0;">${claim.admin_notes||''}</textarea>
                    <button type="submit" name="update_claim" class="button button-primary">Update</button>
                </form>
            `;
            document.getElementById('claimDetails').innerHTML = html;
            document.getElementById('claimAdminModal').style.display = 'block';
        }
        </script>
        <?php
    }
    
    private function update_claim_status() {
        global $wpdb;
        
        $claim_id = intval($_POST['claim_id']);
        $status = sanitize_text_field($_POST['claim_status']);
        $notes = sanitize_textarea_field($_POST['admin_notes']);
        
        $wpdb->update($this->claims_table, 
            ['status' => $status, 'admin_notes' => $notes], 
            ['id' => $claim_id]
        );
        
        echo '<div class="notice notice-success"><p>Claim updated!</p></div>';
    }
    
    // Product Fields
    public function product_fields() {
        echo '<div class="options_group">';
        woocommerce_wp_checkbox([
            'id' => '_enable_warranty',
            'label' => 'Enable Warranty'
        ]);
        woocommerce_wp_text_input([
            'id' => '_warranty_months',
            'label' => 'Warranty Period (months)',
            'type' => 'number',
            'custom_attributes' => ['min' => '1', 'step' => '1']
        ]);
        echo '</div>';
    }
    
    public function save_product_fields($post_id) {
        update_post_meta($post_id, '_enable_warranty', isset($_POST['_enable_warranty']) ? 'yes' : 'no');
        update_post_meta($post_id, '_warranty_months', intval($_POST['_warranty_months'] ?? 0));
    }
    
    // Register from order
    public function register_from_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) return;
        
        foreach ($order->get_items() as $item) {
            $product_id = $item->get_product_id();
            $enable = get_post_meta($product_id, '_enable_warranty', true);
            $months = get_post_meta($product_id, '_warranty_months', true);
            
            if ($enable === 'yes' && $months > 0) {
                $this->create_warranty([
                    'order_id' => $order_id,
                    'product_id' => $product_id,
                    'user_id' => $order->get_user_id(),
                    'customer_name' => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                    'customer_email' => $order->get_billing_email(),
                    'customer_phone' => $order->get_billing_phone(),
                    'purchase_date' => current_time('Y-m-d'),
                    'expiry_date' => date('Y-m-d', strtotime("+$months months"))
                ]);
            }
        }
    }
    
    private function create_warranty($data) {
        global $wpdb;
        $data['warranty_number'] = 'WRN-' . $data['order_id'] . '-' . $data['product_id'] . '-' . time();
        $wpdb->insert($this->warranty_table, $data);
    }
    
    // Frontend Assets
    public function frontend_assets() {
        if (is_page('warranty-verification') || is_account_page() || is_product()) {
            ?>
            <style>
                /* Compact Warranty Badge */
                .swws-warranty-badge {
                    display: inline-flex;
                    align-items: center;
                    background: #f0f7ff;
                    border: 1px solid #c2e0ff;
                    border-radius: 30px;
                    padding: 6px 15px;
                    margin: 10px 0;
                    font-size: 14px;
                    color: #0066c0;
                }
                .swws-warranty-badge .swws-icon {
                    margin-right: 6px;
                    font-size: 16px;
                }
                .swws-warranty-badge .swws-text {
                    font-weight: 500;
                }
                
                /* Verification Page */
                .swws-verification {
                    max-width: 500px;
                    margin: 20px auto;
                    background: #fff;
                    padding: 20px;
                    border-radius: 8px;
                    box-shadow: 0 2px 10px rgba(0,0,0,0.1);
                }
                .swws-tabs {
                    display: flex;
                    gap: 5px;
                    margin-bottom: 20px;
                    border-bottom: 1px solid #ddd;
                    padding-bottom: 10px;
                }
                .swws-tab {
                    padding: 8px 15px;
                    background: none;
                    border: none;
                    cursor: pointer;
                    color: #666;
                }
                .swws-tab.active {
                    color: #0066c0;
                    font-weight: 600;
                    border-bottom: 2px solid #0066c0;
                }
                .swws-input {
                    width: 100%;
                    padding: 10px;
                    margin-bottom: 10px;
                    border: 1px solid #ddd;
                    border-radius: 4px;
                }
                .swws-btn {
                    background: #0066c0;
                    color: white;
                    padding: 10px 20px;
                    border: none;
                    border-radius: 4px;
                    cursor: pointer;
                    width: 100%;
                }
                .swws-btn:hover {
                    background: #004999;
                }
                .swws-btn-small {
                    background: #0066c0;
                    color: white;
                    padding: 5px 10px;
                    border: none;
                    border-radius: 3px;
                    cursor: pointer;
                    font-size: 12px;
                }
                .swws-spinner {
                    display: none;
                    text-align: center;
                    margin: 20px;
                }
                .swws-spinner:after {
                    content: '';
                    display: inline-block;
                    width: 30px;
                    height: 30px;
                    border: 2px solid #f3f3f3;
                    border-top-color: #0066c0;
                    border-radius: 50%;
                    animation: spin 0.8s linear infinite;
                }
                @keyframes spin {
                    to { transform: rotate(360deg); }
                }
                .swws-result {
                    margin-top: 20px;
                }
                .swws-success {
                    background: #d4edda;
                    padding: 15px;
                    border-radius: 4px;
                    color: #155724;
                }
                .swws-error {
                    background: #f8d7da;
                    padding: 15px;
                    border-radius: 4px;
                    color: #721c24;
                }
                
                /* Dashboard */
                .swws-dashboard {
                    max-width: 800px;
                }
                .swws-card {
                    background: #fff;
                    border: 1px solid #ddd;
                    border-radius: 5px;
                    margin-bottom: 15px;
                    padding: 15px;
                }
                .swws-card.active {
                    border-left: 3px solid #28a745;
                }
                .swws-card.expired {
                    border-left: 3px solid #dc3545;
                }
                .swws-card-header {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    margin-bottom: 10px;
                }
                .swws-badge {
                    padding: 3px 8px;
                    border-radius: 3px;
                    font-size: 12px;
                }
                .swws-badge.active {
                    background: #28a745;
                    color: white;
                }
                .swws-badge.expired {
                    background: #dc3545;
                    color: white;
                }
                .swws-card-body p {
                    margin: 5px 0;
                }
                .swws-claims {
                    margin-top: 10px;
                    padding-top: 10px;
                    border-top: 1px dashed #ddd;
                }
                .swws-claim-item {
                    background: #f9f9f9;
                    padding: 10px;
                    margin-bottom: 5px;
                    border-radius: 3px;
                    font-size: 13px;
                }
                .swws-admin-note {
                    margin-top: 5px;
                    padding: 5px;
                    background: #fff;
                    border-left: 2px solid #0066c0;
                }
            </style>
            <?php
        }
    }
    
    // Admin Form Functions
    private function edit_warranty_form($w) {
        ?>
        <div class="wrap">
            <h1>Edit Warranty #<?php echo $w->warranty_number; ?></h1>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="save_warranty">
                <input type="hidden" name="id" value="<?php echo $w->id; ?>">
                <?php wp_nonce_field('save_warranty'); ?>
                
                <table class="form-table">
                    <tr>
                        <th>Customer Name</th>
                        <td><input type="text" name="customer_name" value="<?php echo esc_attr($w->customer_name); ?>" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Email</th>
                        <td><input type="email" name="customer_email" value="<?php echo esc_attr($w->customer_email); ?>" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Phone</th>
                        <td><input type="text" name="customer_phone" value="<?php echo esc_attr($w->customer_phone); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th>Product ID</th>
                        <td><input type="number" name="product_id" value="<?php echo $w->product_id; ?>" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Purchase Date</th>
                        <td><input type="date" name="purchase_date" value="<?php echo $w->purchase_date; ?>" required></td>
                    </tr>
                    <tr>
                        <th>Expiry Date</th>
                        <td><input type="date" name="expiry_date" value="<?php echo $w->expiry_date; ?>" required></td>
                    </tr>
                </table>
                
                <p class="submit">
                    <button type="submit" class="button button-primary">Update</button>
                    <a href="?page=swws-warranties" class="button">Cancel</a>
                </p>
            </form>
        </div>
        <?php
    }
    
    private function view_warranty($w) {
        $product = wc_get_product($w->product_id);
        global $wpdb;
        $claims = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->claims_table} WHERE warranty_id = %d", $w->id));
        ?>
        <div class="wrap">
            <h1>Warranty #<?php echo $w->warranty_number; ?></h1>
            
            <table class="widefat fixed" style="max-width:600px;">
                <tr><th>Customer</th><td><?php echo $w->customer_name; ?></td></tr>
                <tr><th>Email</th><td><?php echo $w->customer_email; ?></td></tr>
                <tr><th>Product</th><td><?php echo $product ? $product->get_name() : 'N/A'; ?></td></tr>
                <tr><th>Purchase Date</th><td><?php echo $w->purchase_date; ?></td></tr>
                <tr><th>Expiry Date</th><td><?php echo $w->expiry_date; ?></td></tr>
            </table>
            
            <h2>Claims (<?php echo count($claims); ?>)</h2>
            <?php if ($claims): ?>
                <table class="widefat fixed">
                    <?php foreach ($claims as $claim): ?>
                    <tr>
                        <td><?php echo $claim->claim_number; ?></td>
                        <td><?php echo ucfirst($claim->claim_type); ?></td>
                        <td><?php echo ucfirst($claim->status); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
    
    public function add_warranty_page() {
        ?>
        <div class="wrap">
            <h1>Add New Warranty</h1>
            <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
                <input type="hidden" name="action" value="save_warranty">
                <?php wp_nonce_field('save_warranty'); ?>
                
                <table class="form-table">
                    <tr>
                        <th>Customer Name *</th>
                        <td><input type="text" name="customer_name" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Email *</th>
                        <td><input type="email" name="customer_email" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Phone</th>
                        <td><input type="text" name="customer_phone" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th>Product ID *</th>
                        <td><input type="number" name="product_id" class="regular-text" required></td>
                    </tr>
                    <tr>
                        <th>Purchase Date *</th>
                        <td><input type="date" name="purchase_date" value="<?php echo date('Y-m-d'); ?>" required></td>
                    </tr>
                    <tr>
                        <th>Expiry Date *</th>
                        <td><input type="date" name="expiry_date" value="<?php echo date('Y-m-d', strtotime('+1 year')); ?>" required></td>
                    </tr>
                </table>
                
                <p class="submit">
                    <button type="submit" class="button button-primary">Save</button>
                    <a href="?page=swws-warranties" class="button">Cancel</a>
                </p>
            </form>
        </div>
        <?php
    }
    
    public function save_warranty() {
        if (!wp_verify_nonce($_POST['_wpnonce'], 'save_warranty') || !current_user_can('manage_woocommerce')) {
            wp_die('Unauthorized');
        }
        
        global $wpdb;
        
        $data = [
            'warranty_number' => isset($_POST['id']) && $_POST['id'] ? sanitize_text_field($_POST['warranty_number']) : 'WRN-' . time() . '-' . rand(100,999),
            'customer_name' => sanitize_text_field($_POST['customer_name']),
            'customer_email' => sanitize_email($_POST['customer_email']),
            'customer_phone' => sanitize_text_field($_POST['customer_phone']),
            'product_id' => intval($_POST['product_id']),
            'order_id' => intval($_POST['order_id'] ?? 0),
            'purchase_date' => sanitize_text_field($_POST['purchase_date']),
            'expiry_date' => sanitize_text_field($_POST['expiry_date'])
        ];
        
        if (!empty($_POST['id'])) {
            $wpdb->update($this->warranty_table, $data, ['id' => intval($_POST['id'])]);
        } else {
            $wpdb->insert($this->warranty_table, $data);
        }
        
        wp_redirect(admin_url('admin.php?page=swws-warranties'));
        exit;
    }
    
    public function delete_warranty() {
        if (!wp_verify_nonce($_GET['_wpnonce'], 'delete_warranty') || !current_user_can('manage_woocommerce')) {
            wp_die('Unauthorized');
        }
        
        global $wpdb;
        $wpdb->delete($this->warranty_table, ['id' => intval($_GET['id'])]);
        
        wp_redirect(admin_url('admin.php?page=swws-warranties'));
        exit;
    }
    
    public function export_warranties() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');
        
        global $wpdb;
        $warranties = $wpdb->get_results("SELECT * FROM {$this->warranty_table} ORDER BY id DESC");
        
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="warranties-' . date('Y-m-d') . '.csv"');
        
        $f = fopen('php://output', 'w');
        fputcsv($f, ['ID', 'Warranty #', 'Customer', 'Email', 'Phone', 'Product ID', 'Order ID', 'Purchase Date', 'Expiry Date', 'Status', 'Registered']);
        
        foreach ($warranties as $w) {
            fputcsv($f, (array)$w);
        }
        
        fclose($f);
        exit;
    }
    
    public function export_claims() {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');
        
        global $wpdb;
        $claims = $wpdb->get_results("SELECT * FROM {$this->claims_table} ORDER BY id DESC");
        
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="claims-' . date('Y-m-d') . '.csv"');
        
        $f = fopen('php://output', 'w');
        fputcsv($f, ['ID', 'Claim #', 'Warranty ID', 'Customer', 'Email', 'Type', 'Description', 'Status', 'Submitted']);
        
        foreach ($claims as $c) {
            fputcsv($f, (array)$c);
        }
        
        fclose($f);
        exit;
    }
    
    public function ajax_update_claim_status() {
        check_ajax_referer('admin_ajax', 'nonce');
        
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => 'Unauthorized']);
        }
        
        global $wpdb;
        
        $claim_id = intval($_POST['claim_id']);
        $status = sanitize_text_field($_POST['status']);
        $notes = sanitize_textarea_field($_POST['notes']);
        
        $result = $wpdb->update($this->claims_table, 
            ['status' => $status, 'admin_notes' => $notes], 
            ['id' => $claim_id]
        );
        
        if ($result) {
            wp_send_json_success(['message' => 'Claim updated']);
        } else {
            wp_send_json_error(['message' => 'Error updating claim']);
        }
    }
    
    public function check_tables() {
        $this->create_tables();
    }
    
    private function handle_claim_submission() {
        // Handled by AJAX
    }
}

SimpleWarrantySystem::instance();

// Activation Hook
register_activation_hook(__FILE__, function() {
    $instance = SimpleWarrantySystem::instance();
    $instance->activate();
});