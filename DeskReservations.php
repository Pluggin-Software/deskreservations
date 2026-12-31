<?php /** @noinspection PhpVariableNamingConventionInspection */

declare(strict_types=0);
/**
 * Created by:
 * User: kbruce
 * Date: 6/8/21
 * Time: 2:41 PM
 */

namespace estuaries_modules\DeskReservations;


use estuaries\Authentication;
use estuaries\Core;
use estuaries\DB;
use estuaries\Export;
use estuaries\Forms;
use estuaries_modules\Google\GoogleAPI;
use estuaries\Mailer;
use estuaries\Modules;
use estuaries\ModulesInterface;
use estuaries\Settings;
use estuaries\SimpleCRUD;
use estuaries\Templater;
use estuaries\User;
use estuaries\UsersExternal;
use Google_Service_Exception;

/**
 * Class Store
 * @package estuaries_modules
 */
class DeskReservations extends Modules implements ModulesInterface
{
    /*
     * The methods a request may name; PostRouter refuses anything else before
     * the constructor runs. The first three are the booking page's own AJAX
     * calls (javascript.js), generate_standard_holidays is the Holidays Admin
     * form, and widget is the dashboard's fetch. initial_week is rendered by
     * rout_index() in PHP and nothing posts to it since 1.10.5.
     *
     * Before this every public method was a handler. calendar_event_delete()
     * took an event id from the request and deleted it off the shared desk
     * calendar, and delete() removed any reservation by id — for anyone,
     * signed in or not, because authenticator_roles_redirect() in the
     * constructor only sets a 401 header on an ajax post and lets the method
     * run. Each handler listed here makes its own check.
     *
     * process() is deliberately absent: nothing posts here without a
     * usemethod, and its usemethod branch would call any method by name.
     *
     * offsite_panel, save_offsite and remove_offsite are the Off-Site day
     * panel (1.14.0).
     */
    public const REQUEST_METHODS = [
        'week_navigator',
        'get_week_ajax',
        'add_room_reservation',
        'generate_standard_holidays',
        'widget',
        //Off-Site (1.14.0): the day panel and its two writes, each gated in itself
        'offsite_panel',
        'save_offsite',
        'remove_offsite',
        //Reports (1.15.0): the two lists' live search, sort and pager; reads,
        //each gated in itself (the people list is admins only)
        'ajax_reports_people',
        'ajax_reports_days',
        //Settings (1.16.0): the Settings screen's form; admins only, gated in itself
        'save_settings',
        //Floor plan (1.16.0): the editor's picture upload and layout save;
        //admins only, gated in themselves. ajax_plan_discard (1.16.1) removes
        //an uploaded picture Save layout never used.
        'ajax_plan_upload',
        'ajax_plan_save',
        'ajax_plan_discard',
    ];

    public DB $db;
    public $site_domain;
    public bool $is_admin = false;
    public bool $is_user = false;
    public User $userObj;
    public array $simplecrud_arr;
    public array $url_array;
    
    /** Marks a booking's google_calendar_id while its claim is in flight; see claim_desk(). */
    const CLAIM_PREFIX = 'claim:';

    /*
     * The Settings keys this module keeps in core_settings (1.16.0), read with
     * Settings::get() and written with Settings::set(). The five PLAN_ keys
     * are the floor plan: its background image, the image's height over its
     * width, its alt text, the caption under it and the text version.
     */
    const PLAN_IMAGE = 'desk_plan_image';
    const PLAN_RATIO = 'desk_plan_ratio';
    const PLAN_ALT = 'desk_plan_alt';
    const PLAN_CAPTION = 'desk_plan_caption';
    const PLAN_TEXT = 'desk_plan_text';
    const CALENDAR_SETTING = 'desk_reservations_calendar_id';

    /*
     * The Google calendar each booking is copied to as an all-day event, from
     * calendar_id(): the Settings screen's value, else
     * config['api']['reservations_calendar_id'] in /config/config.php, else
     * nothing. Blank means bookings are saved with no calendar event at all —
     * calendar_event_set(), _delete() and _update() do not call Google.
     *
     * Until 1.16.0 this defaulted to one site's own calendar id written into
     * the class, so every site that had not set the config key booked onto
     * that calendar (local and dev included, because the Google token they
     * hold is the real one).
     */
    public $google_cal_id = '';
    private $google_obj;
    
    private UsersExternal $extUserObj;
    
    use Forms;
    
    /**
     * Store constructor.
     * @param Core $core
     * @param array $get
     * @param array $post
     * @param array $session
     * @param string $module_name
     * @param null $attachment_id
     */
    public function __construct(Core $core, $get = [], $post = [], &$session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = null)
    {
        $module_name = 'DeskReservations';
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        // purify the links
        $this->module_links(__CLASS__);
        
        //if you are not authenticated, go to checkout
        Authentication::authenticator_roles_redirect([3]);
        
        //set the page content wrapper to zero padding
        //$this->core->template['content_wrapper_class'] = 'no-padding';
        
        //base url
        $this->base_url = $this->url_up_to_module;
        
        $this->url_array = $this->core->module_url_array;
        
        //sets class-related role IDs for use in class
        /*
         * ?? [] because the key is ABSENT whenever the module is built outside
         * a page render — WelcomeEmail does exactly that to ask for the guide,
         * and a CLI script does it too. set_roles() takes `array`, so a missing
         * key is a TypeError, not a default; and the warning that precedes it is
         * echoed into whatever response is being assembled, which breaks an
         * admin's AJAX call. Matching CQ, ShortLink and KnowledgeRepo, which
         * have guarded this for a while.
         */
        $this->set_roles($session['user_roles'] ?? []);
        
        $this->google_cal_id = $this->calendar_id();

        $this->google_obj = new GoogleAPI($this->core, $this->get, $this->post, $this->session);
        
        //instatiate user object
        $this->userObj = new User($core,$get,$post, $this->core->session);
    
        $this->extUserObj = new UsersExternal($this->core,$this->get,$this->post,$this->session);
        
        if($this->site_domain == '') {
            
            $this->site_domain = $this->core->config['url'];
        }
        
        $this->loader();
        
        $this->simplecrud_arr = [
            'desks' => [
                'page_title' => 'Desks',
                'item_name' => 'desk',
                'page_url' => $this->links['rooms'],
                'tablename' => 'DeskReservations_desks',
                'fieldname_labels' => ['user_id'=>'Desk Owner (for static desks)'],
                //The list's column headings (options[field]['label']), which
                //fieldname_labels does not reach: without them the list showed
                //"room number" and "user id". input_prefs.label keeps the form's
                //own wording where it differs, since a form falls back to the
                //outer label.
                'options' => [
                    'room_number' => ['label' => 'Room'],
                    'desk_number' => ['label' => 'Desk'],
                    'user_id'     => ['label' => 'Owner', 'input_prefs' => ['label' => 'Desk Owner (for static desks)']],
                    'comments'    => ['label' => 'Notes', 'input_prefs' => ['label' => 'Comments']],
                ],
                'showinlist' => ['room_number', 'desk_number', 'user_id', 'comments'],
                'showinsingle' => ['room_number', 'desk_number', 'standing_desk', 'number_of_monitors', 'has_desktop_computer', 'comments', 'user_id'],
                //The floor plan editor owns these (1.16.0). In the form they
                //would post '' and save an unplaced desk at 0,0 on every edit.
                'not_in_form' => ['plan_x', 'plan_y', 'plan_w', 'plan_h'],
                //SimpleCRUD starts from [1, 2] and merges this in, so an empty
                //array left add, edit and delete to site admins only — a
                //[Desk Reservations] Admin could open this list and change
                //nothing on it. The id comes from config.php via
                //set_module_config(), the same lookup set_roles() uses.
                'admin_roles' => [$this->module_config['roles']['[Desk Reservations] Admin']],
                'orderby' => 'room_number,desk_number'
            ],
            //Holidays are the other half of what an admin maintains here. A row
            //in this table takes that date out of the week entirely —
            //day_of_week_array_generator() renders it as a Holiday panel with
            //no desks — so until now adding one meant an INSERT by hand.
            //
            //Only one field, and it is the whole point: the date.
            'holidays' => [
                'page_title' => 'Holidays',
                'item_name' => 'holiday',
                'page_url' => $this->links['holidays'],
                'tablename' => 'Deskreservations_holidays',
                'fieldname_labels' => ['date' => 'Holiday'],
                'options' => [
                    'date' => ['label' => 'Date', 'input_prefs' => ['label' => 'Holiday']],
                ],
                'showinlist' => ['date'],
                'showinsingle' => ['date'],
                //Same gate as the desks list above: SimpleCRUD starts from
                //[1, 2] and merges this in.
                'admin_roles' => [$this->module_config['roles']['[Desk Reservations] Admin']],
                //Field name, with the direction after a pipe. SimpleCRUD splits
                //on '|' and appends its own direction otherwise, so the more
                //natural-looking 'date DESC' becomes "date DESC ASC" — a syntax
                //error that returns an empty list rather than an error.
                'orderby' => 'date|DESC'
            ]
        ];
    }
    
    /**
     * @param array $get
     * @param array $post
     */
    public function process($get = [], $post = [])
    {
    
        if (isset($post['action'])) {
            if ($post['action'] == 'add') { //we are adding an item
            
                $this->add($get, $post);
            } elseif ($post['action'] == 'edit') { //we are editing a specific item
                $this->edit($post['id'], $get, $post);
            } elseif ($post['action'] == 'delete') { //we are deleting a specific item
            
                return $this->delete($post['id'], $get, $post);
            } elseif (isset($post['usemethod'])) {
            
                $method = $post['usemethod'];
            
                return $this->$method($post['method_attribute_to_pass']);
            }
        } else { //default view or other actions
        
            return $this->view(null, $get, $post);
        }
    
        return false;
    }
    
    
    
    /**
     * @param array $get
     * @param array $post
     */
    public function add($get = [], $post = [])
    {
    }

    /**
     * @param $id
     * @param array $get
     * @param array $post
     */
    public function edit($id, $get = [], $post = [])
    {
    }
    
    /**
     * @param $id
     * @param array $get
     * @param array $post
     */
    public function delete($id, $get = [], $post = []): bool
    {
        $post['user_id'] = $post['user_id'] ?? null;
        $id2delete = $id ?? $post['DeskReservations_id'];
        $post['users_external_id'] = $post['users_external_id'] ?? null;
        //dump([$post['date'],$post['user_id']]);
        if($res = $this->get_reservation($id2delete,$post['date'],$post['user_id'],$post['users_external_id'])) {

            //dump($res);
            //make sure the Google event was deleted
            if($this->calendar_event_delete($res[0]['google_calendar_id'])) {
                
                // if it's reserved for an external user, delete it by date and users_external_id
                if(isset($post['users_external_id'])) {
    
                    if($this->db->delete("DELETE FROM DeskReservations WHERE date=:date AND users_external_id=:users_external_id ",["users_external_id"=>$post['users_external_id'],"date"=>$post['date']])) {
        
                        return true;
                    }
                } else { // it's an internal user, delete it by date and user_id
                    
                    if($this->db->delete("DELETE FROM DeskReservations WHERE DeskReservations_id=:id2delete ",["id2delete"=>$id2delete])) {
        
                        return true;
                    }
                }
            }
        }
    
        return false;
    }
    
    /**
     * @param array $vars_array
     */
    public function form_prep(array $vars_array)
    {
        // TODO: Implement form_prep() method.
    }
    
    /*
     * views
     * */
    
    public function rout_index($get = [], $post = []) :string {
    
        $toolbar_type = $this->set_area_flag('dashboard');

        $temp['desk_form'] = $this->initial_week();
        //dump($date_range_array);
        $temp['is_admin'] = $this->is_admin ?? null;
        //The admin buttons used to hardcode /desk-reservations/m~/rooms, which
        //404s — this module is mounted at /apps/desk-reservations. links[] is
        //resolved by module_links() against the page it is actually on.
        $temp['links'] = $this->links;
        
        $usr = new User($this->core, $this->get, $this->post, $this->session);
    
        //null, not 0: select_drop() asks isset($required), so a 0 still drew
        //"Staff member *" — and the field is optional when booking for a guest.
        $temp['userdrop'] = $usr->user_drop($this->session['user']['user_id'], 'Staff member', 'user_id', null, select_id: 'useridd', alternate_no_select_label: 'Choose a staff member');
    
        $temp['user_other_email'] = $this->text_type_ahead_autocomplete(
            'Guest email',
            'user_other_email',
            null,
            'user_other_email',
            'email',
            extra_attributes: [
                'placeholder'=>'Start typing to find a guest'
            ],
            useclass_to_get_array: 'estuaries\\UsersExternal',
            usemethod_to_get_array: 'ajax_get_user_by_email');
        $temp['user_other_name'] = $this->text('Guest name','user_other_name',null,'user_other_name',extra_attributes: ['placeholder'=>'First and last name', 'autocomplete' => 'off']);

        //"Booking for: {name} · Change" (1.11.1). Most people book for
        //themselves, so the picker is folded away behind one line naming who
        //the grid is for; javascript.js keeps that line in step with the picker.
        $me = (int) ($this->session['user']['user_id'] ?? 0);
        $temp['me_id']   = $me;
        $temp['me_name'] = htmlspecialchars($this->person_name($me), ENT_QUOTES);
        $temp['upcoming'] = $this->upcoming_strip($this->default_to_me([]));
        //The key's "Floor plan is under the table" link, only when there is one
        //(1.16.0): with no picture the table draws no plan for #map to reach.
        $temp['has_plan'] = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? '')) !== '';

        $wrap_temp['content'] = Templater::fill_template($this->module_path . '/assets/templates/content-dashboard.twig',
            null, $temp);
    
        return $this->get_admin_wrapper($wrap_temp);
    }
    
    public function rout_rooms($get = [], $post = []): string {

        $this->set_area_flag('rooms_admin');

        //is_admin already means [1, 2, [Desk Reservations] Admin] — set_roles()
        //builds it from exactly those ids — so ask it directly.
        //
        //This used to pass the bool itself to is_allowed() as though it were a
        //list of role ids. Authentication::is_allowed() then evaluated true[0];
        //empty() swallows the offset notice, so it answered true for a reason
        //that had nothing to do with the roles it was handed. Right outcome,
        //by luck, through a check that was not checking anything.
        if (!$this->is_admin) {
            header("Location: {$this->links['index']}");

            //header() only queues a redirect. Without this the method carried
            //on and built a page body for a request already on its way
            //elsewhere — and returned false from a :string method, which weak
            //mode quietly turned into ''.
            exit;
        }

        return $this->admin_screen(
            $this->module_simplecrud('desks', $get, $post),
            'Every desk on the booking grid. A desk with an owner shows on the grid as that person\'s assigned desk.'
        );
    }
    
    public function rout_holidays($get = [], $post = []): string {

        $this->set_area_flag('holidays_admin');

        if (!$this->is_admin) {
            header("Location: {$this->links['index']}");
            exit;
        }

        //Saving a holiday here always lands back on this page, so a holiday
        //added or restored by hand (not through the standard-holidays
        //generator, which sweeps its own dates) gets its day wiped too, right
        //away (Kevin, 2026-11-20).
        $this->sweep_future_holidays();

        return $this->admin_screen(
            $this->module_simplecrud('holidays', $get, $post),
            'A holiday takes its date out of the booking week: the grid shows the day as a holiday, nobody can book a desk on it, and any desk bookings or off-site entries already on it are removed.',
            $this->holiday_generator_form()
        );
    }

    /**
     * The Settings screen (1.16.0): for now one field, the Google calendar
     * desk bookings are copied to. The config fallback, if a server sets one,
     * shows as the field's placeholder so a blank field still says where
     * bookings go.
     *
     * Not an admin: signed out gets the sign-in prompt, signed in a plain
     * line, never a redirect that leaves them wondering where the page went.
     */
    public function rout_settings($get = [], $post = []): string
    {
        $this->set_area_flag('settings');

        if (!$this->is_admin) {
            if (!$this->signed_in()) {
                return $this->login_prompt();
            }

            return '<div class="es_dr_page"><p>Settings are for Desk Reservations admins.</p></div>';
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-settings.twig', null, [
            'index_href'    => $this->links['index'] ?? '',
            'action'        => $this->links['settings'] ?? '',
            'calendar_id'   => trim((string) \estuaries\Settings::get($this->core, self::CALENDAR_SETTING)),
            'calendar_hint' => $this->config_calendar_id(),
        ]);
    }

    /**
     * The Settings form's save. Admins only; a blank calendar clears the
     * setting (null), which hands back to the config fallback, or to no
     * calendar at all. Answers the plain form post the way
     * generate_standard_holidays() does: a queued message and a redirect.
     *
     * A non-blank id is checked against Google first (1.16.1): a 404 or 403
     * means the id is wrong or not shared with this site's Google account,
     * and every booking would otherwise fail silently from then on — that id
     * is refused and nothing is saved. Any other failure (a network blip, a
     * quota) is not the id's fault, so the setting is still saved, with a
     * warning it could not be checked just now. A debug site never calls
     * Google for real ($core->debug), so the check is skipped there and the
     * id is simply trusted. With no Google object at all (null, or never
     * configured) there is no check possible either, and it is skipped the
     * same way — quietly, with no "couldn't be reached" warning, since
     * nothing was actually attempted.
     */
    public function save_settings($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(null, 'Settings are for Desk Reservations admins.', $this->links['index'] ?? '/');

            return false;
        }

        $calendar = mb_substr(trim((string) ($post['calendar_id'] ?? '')), 0, 255);
        $user_id  = isset($this->session['user']['user_id']) ? (int) $this->session['user']['user_id'] : null;

        $message = 'Settings saved.';

        if ($calendar !== '' && !$this->core->debug && $this->google_obj !== null) {
            try {
                $this->google_obj->get_calendar_events($calendar, 'now', '+1 day');
            } catch (Google_Service_Exception $e) {
                if (in_array((int) $e->getCode(), [403, 404], true)) {
                    $this->core->post_save_action(
                        null,
                        "Google can't find that calendar, or this site's Google account can't see it. Check the calendar id and its sharing.",
                        $this->links['settings'] ?? '/'
                    );

                    return false;
                }

                $this->core->logger(serialize(['DeskReservations' => 'save_settings', 'google_api_error' => $e->getMessage()]));
                $message = "Saved, but Google couldn't be reached to check the calendar. Bookings will show an error if the id is wrong.";
            } catch (\Throwable $e) {
                $this->core->logger(serialize(['DeskReservations' => 'save_settings', 'google_api_error' => $e->getMessage()]));
                $message = "Saved, but Google couldn't be reached to check the calendar. Bookings will show an error if the id is wrong.";
            }
        }

        if (!\estuaries\Settings::set($this->core, self::CALENDAR_SETTING, $calendar === '' ? null : $calendar, $user_id)) {
            $this->core->post_save_action(null, 'The settings could not be saved. Try again in a minute.', $this->links['settings'] ?? '/');

            return false;
        }

        $this->core->post_save_action($message, null, $this->links['settings'] ?? '/');

        return true;
    }

    /** The largest floor plan picture ajax_plan_upload() takes: 5 MB. */
    const PLAN_MAX_BYTES = 5242880;

    /** What a floor plan picture may be, by extension and by what its bytes say it is. */
    const PLAN_EXTENSIONS = ['png', 'jpg', 'jpeg'];
    const PLAN_MIME_TYPES = ['image/png', 'image/jpeg'];
    /** The stored name's extension, from the picture's bytes, never its name. */
    const PLAN_MIME_EXTENSIONS = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    /**
     * The floor plan editor's Upload (1.16.0): the office picture the desks
     * are placed on. Admins only. PNG or JPEG, 5 MB at most, checked by name,
     * by its bytes (finfo) and by being a picture getimagesize() can read, so
     * an SVG — which can carry script — never reaches the uploads folder, by
     * any name.
     *
     * Stored under a random name in uploads/desk-plan, with the extension its
     * bytes say (a PNG named plan.jpg is stored as a .png). Since 1.16.1 this
     * no longer touches PLAN_IMAGE or PLAN_RATIO: the picture waits on disk
     * until ajax_plan_save() posts its file id back as `plan_file_id`, which
     * is where it actually becomes the plan. Cancel in the editor therefore
     * needs nothing undone here; an upload nobody saves is cleaned up by
     * ajax_plan_discard() instead.
     *
     * Answers JSON: {"file_id": int, "image": url, "ratio": n}, or
     * {"error": "…"}. ratio is height over width AFTER EXIF orientation
     * (FloorPlan::image_ratio()), so a phone photo taken sideways is not
     * drawn sideways.
     */
    public function ajax_plan_upload($get = [], $post = []): string
    {
        if (!$this->is_admin) {
            return $this->json(['error' => 'Only Desk Reservations admins can change the floor plan.']);
        }

        $not_a_picture = 'The floor plan must be a PNG or JPEG picture.';

        $file = $this->uploaded_file();
        if (!is_array($file) || is_array($file['name'] ?? null) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return $this->json(['error' => 'Choose a picture of your office to upload.']);
        }

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return $this->json(['error' => 'The picture is over 5 MB. Save it smaller and try again.']);
        }

        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
            return $this->json(['error' => "The picture didn't arrive. Try again."]);
        }

        if (max((int) @filesize($tmp), (int) ($file['size'] ?? 0)) > self::PLAN_MAX_BYTES) {
            return $this->json(['error' => 'The picture is over 5 MB. Save it smaller and try again.']);
        }

        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::PLAN_EXTENSIONS, true)) {
            return $this->json(['error' => $not_a_picture]);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!in_array($mime, self::PLAN_MIME_TYPES, true)) {
            return $this->json(['error' => $not_a_picture]);
        }

        $size = @getimagesize($tmp);
        if ($size === false || (int) $size[0] <= 0 || (int) $size[1] <= 0) {
            return $this->json(['error' => $not_a_picture]);
        }

        $bytes  = (string) file_get_contents($tmp);
        $stored = $this->uploads()->store($bytes, 'floor-plan.' . self::PLAN_MIME_EXTENSIONS[$mime], 'desk-plan', true);
        if (!is_array($stored) || empty($stored['url']) || empty($stored['id'])) {
            return $this->json(['error' => 'The picture could not be saved.']);
        }

        $ratio = FloorPlan::image_ratio($bytes, (int) $size[0], (int) $size[1]);

        return $this->json(['file_id' => (int) $stored['id'], 'image' => (string) $stored['url'], 'ratio' => $ratio]);
    }

    /**
     * The editor's Save layout (1.16.1): where each desk sits on the plan, in
     * percent of the picture, and the plan's caption, text version and alt
     * text. Admins only.
     *
     * Posts `positions`, JSON of desk id => {x, y, w, h} or null (taken off
     * the plan), for the desks that changed; FloorPlan::clean() drops any id
     * that is not a live desk and clamps the rest onto the picture. The words
     * are kept as plain text (trimmed and length capped; the templates that
     * print them are autoescaped); a blank one is cleared, so the alt text
     * falls back to its default.
     *
     * `plan_file_id` is the picture ajax_plan_upload() stored, waiting to
     * become the plan — this is where an upload actually takes effect.
     * Checked, and refused with nothing saved at all (not even the positions
     * or the words) BEFORE anything else is written, unless it names a
     * not-deleted `core_files` row store() itself wrote into the desk-plan
     * folder: is_desk_plan_file() builds that folder's prefix the same way
     * CoreUploads::store() does and requires an exact match with no `..`,
     * never a loose substring check. The ratio is never taken from the post —
     * it is read back off the file on disk, after EXIF orientation
     * (FloorPlan::image_ratio()), so a crafted ratio can never distort the
     * plan. Once the new picture is set, the picture it replaces is removed
     * through CoreUploads::delete(), but only when that old picture is
     * itself a non-deleted desk-plan upload — a plan set straight in Settings
     * before 1.16.1 had no `core_files` row of its own and is simply left in
     * place.
     *
     * Answers as a booking does — {"message", "date", "table", "strip"}, the
     * week on screen (`week_start`) redrawn — or {"error": "…"}.
     */
    public function ajax_plan_save($get = [], $post = []): string
    {
        if (!$this->is_admin) {
            return $this->json(['error' => 'Only Desk Reservations admins can change the floor plan.']);
        }

        $positions = json_decode((string) ($post['positions'] ?? ''), true);
        if (!is_array($positions)) {
            return $this->json(['error' => 'The layout could not be read. Reload the page and try again.']);
        }

        $current_image = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? ''));
        $new_image = null;
        $new_ratio = null;
        $old_image_to_delete = null;

        $plan_file_id = isset($post['plan_file_id']) && $post['plan_file_id'] !== '' ? (int) $post['plan_file_id'] : 0;
        if ($plan_file_id > 0) {
            $file = $this->uploads()->get_entry($plan_file_id);
            $path = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
            if (!is_array($file) || $file === [] || (int) ($file['deleted'] ?? 0) !== 0 || !$this->is_desk_plan_file($path)) {
                return $this->json(['error' => 'That picture is no longer available. Upload it again.']);
            }

            if ($path !== $current_image) {
                $full  = $this->core->app_root . $path;
                $size  = @getimagesize($full);
                $bytes = $size !== false ? (string) @file_get_contents($full) : '';
                if ($size === false || (int) $size[0] <= 0 || (int) $size[1] <= 0 || $bytes === '') {
                    return $this->json(['error' => "That picture could not be read. Upload it again."]);
                }

                $new_image = $path;
                $new_ratio = FloorPlan::image_ratio($bytes, (int) $size[0], (int) $size[1]);
                $old_image_to_delete = $current_image !== '' ? $current_image : null;
            }
        }

        $live = array_column(
            $this->db->select("SELECT DeskReservations_desks_id FROM DeskReservations_desks WHERE deleted = 0", []) ?: [],
            'DeskReservations_desks_id'
        );

        $failed = false;
        foreach (FloorPlan::clean($positions, $live) as $id => $at) {
            $saved = $this->db->update(
                "UPDATE DeskReservations_desks SET plan_x = :x, plan_y = :y, plan_w = :w, plan_h = :h WHERE DeskReservations_desks_id = :id",
                [
                    'x'  => $at['x'] ?? null,
                    'y'  => $at['y'] ?? null,
                    'w'  => $at['w'] ?? null,
                    'h'  => $at['h'] ?? null,
                    'id' => (int) $id,
                ]
            );
            $failed = $failed || !$saved;
        }

        $user_id = isset($this->session['user']['user_id']) ? (int) $this->session['user']['user_id'] : null;

        //Tracked apart from $failed: the old picture is only ever removed
        //once the new one has actually taken its place in Settings. If
        //either write fails, PLAN_IMAGE may still be pointing at the old
        //path (or, worse, now be out of step with PLAN_RATIO) — deleting the
        //old file in that case would leave the plan pointing at a file that
        //no longer exists.
        $image_ok = true;
        if ($new_image !== null) {
            $image_ok = Settings::set($this->core, self::PLAN_IMAGE, $new_image, $user_id)
                && Settings::set($this->core, self::PLAN_RATIO, (string) $new_ratio, $user_id);
            $failed = !$image_ok || $failed;
        }

        foreach ([self::PLAN_CAPTION => ['caption', 255], self::PLAN_TEXT => ['text', 4000], self::PLAN_ALT => ['alt', 255]] as $key => [$field, $max]) {
            if (!array_key_exists($field, $post)) {
                continue;
            }
            //is_string(), not a (string) cast: a posted caption[]=... arrives
            //as an array, and casting it would raise "Array to string
            //conversion" into the JSON reply. Anything not a plain string is
            //treated the same as blank.
            $value = is_string($post[$field]) ? mb_substr(trim($post[$field]), 0, $max) : '';
            $failed = !Settings::set($this->core, $key, $value === '' ? null : $value, $user_id) || $failed;
        }

        if ($old_image_to_delete !== null && $image_ok) {
            $this->delete_desk_plan_file_by_path($old_image_to_delete);
        }

        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));
        $message = $failed
            ? ['text' => 'Some of the floor plan did not save. Try again in a minute.', 'type' => 'error']
            : ['text' => 'Floor plan saved', 'type' => 'success'];

        return $this->booking_answer($message, $this->default_to_me($post), null);
    }

    /**
     * Discards a floor plan picture ajax_plan_upload() stored but Save
     * layout never used (1.16.1): the editor's Cancel, and a second upload
     * replacing a first one not yet saved. Admins only. Refuses the current
     * PLAN_IMAGE and anything not a not-deleted desk-plan upload, the same
     * check ajax_plan_save() makes before it will act on a `plan_file_id`.
     *
     * Answers JSON: {"ok": true}, or {"error": "…"}.
     */
    public function ajax_plan_discard($get = [], $post = []): string
    {
        if (!$this->is_admin) {
            return $this->json(['error' => 'Only Desk Reservations admins can change the floor plan.']);
        }

        $plan_file_id = isset($post['plan_file_id']) && $post['plan_file_id'] !== '' ? (int) $post['plan_file_id'] : 0;
        if ($plan_file_id <= 0) {
            return $this->json(['error' => 'Nothing to discard.']);
        }

        $file = $this->uploads()->get_entry($plan_file_id);
        $path = is_array($file) ? (string) ($file['file_path'] ?? '') : '';
        if (!is_array($file) || $file === [] || (int) ($file['deleted'] ?? 0) !== 0 || !$this->is_desk_plan_file($path)) {
            return $this->json(['error' => 'That picture is no longer available.']);
        }

        $current_image = trim((string) (Settings::get($this->core, self::PLAN_IMAGE) ?? ''));
        if ($current_image !== '' && $current_image === $path) {
            return $this->json(['error' => 'That picture is the current floor plan and cannot be discarded.']);
        }

        $this->uploads()->delete($plan_file_id);

        return $this->json(['ok' => true]);
    }

    /**
     * The relative-path prefix CoreUploads::store() writes a desk-plan
     * upload under, built the same way store() builds it: the site's own
     * upload folder, then the 'desk-plan' segment as safe_folder() would
     * normalize it, with a trailing slash.
     */
    private function desk_plan_folder_prefix(): string
    {
        $base   = rtrim((string) ($this->core->config['site_upload_directory'] ?? '/assets/uploads'), '/');
        $folder = \estuaries\CoreUploads::safe_folder('desk-plan') ?? '/desk-plan';

        return $base . $folder . '/';
    }

    /**
     * Whether $file_path is a file store() wrote into the desk-plan folder:
     * an exact match against the prefix store() builds, no `..` anywhere,
     * and nothing after the prefix but a bare file name — never a loose
     * substring match, which a crafted path elsewhere on the site would also
     * satisfy.
     *
     * Repeated slashes are collapsed on both sides before comparing.
     * desk_plan_folder_prefix() rtrims the configured site_upload_directory,
     * but CoreUploads::store() does not, so a server configured with a
     * trailing slash ('/assets/uploads/') has store() write
     * '/assets/uploads//desk-plan/x.png' — a literal doubled slash the
     * un-normalized prefix never matched, refusing every save. Collapsing
     * '//' to '/' on both strings only removes empty path segments; it can
     * never turn one path segment into two, so it does not weaken the
     * no-subfolder rule below.
     */
    private function is_desk_plan_file(string $file_path): bool
    {
        if ($file_path === '' || str_contains($file_path, '..')) {
            return false;
        }

        $prefix = preg_replace('~/+~', '/', $this->desk_plan_folder_prefix());
        $path   = preg_replace('~/+~', '/', $file_path);
        if (!str_starts_with($path, $prefix)) {
            return false;
        }

        return !str_contains(substr($path, strlen($prefix)), '/');
    }

    /**
     * The picture PLAN_IMAGE used to point at, removed through
     * CoreUploads::delete() — but only when it is still a non-deleted
     * desk-plan upload of its own. A picture Settings held before 1.16.1 (set
     * straight on PLAN_IMAGE, with no core_files row store() wrote) is left
     * on disk rather than guessed at.
     */
    private function delete_desk_plan_file_by_path(string $file_path): void
    {
        if (!$this->is_desk_plan_file($file_path)) {
            return;
        }

        $old_file = $this->db->select(
            "SELECT core_files_id FROM core_files WHERE file_path = :path AND deleted = 0",
            ['path' => $file_path],
            1
        );
        if (is_array($old_file) && isset($old_file['core_files_id'])) {
            $this->uploads()->delete((int) $old_file['core_files_id']);
        }
    }

    /**
     * The picture posted to ajax_plan_upload(), as $_FILES holds it, or null.
     * Only a file PHP itself received counts. A test subclass hands one in.
     */
    protected function uploaded_file(): ?array
    {
        $file = $_FILES['plan'] ?? null;
        if (!is_array($file)) {
            return null;
        }
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
            && !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            return null;
        }

        return $file;
    }

    /** Where ajax_plan_upload() stores the picture. A test subclass hands in a stub. */
    protected function uploads(): \estuaries\CoreUploads
    {
        return new \estuaries\CoreUploads($this->core);
    }

    /**
     * Every not-deleted holiday dated today or later, wiped of whatever is
     * still on it. Cheap on purpose: one SELECT of future holiday dates, then
     * clear_holiday()'s own one booking SELECT and one COUNT per date — so
     * opening this page never does more work than the generator already does
     * per date it touches.
     *
     * A holiday already swept (by this or the generator) costs nothing extra
     * the next time: clear_holiday() finds nothing left to remove.
     */
    private function sweep_future_holidays(): void
    {
        $dates = $this->db->select(
            "SELECT `date` FROM Deskreservations_holidays WHERE deleted = 0 AND `date` >= :today",
            ['today' => date('Y-m-d')]
        ) ?: [];

        $cleared = ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        foreach ($dates as $row) {
            $result = $this->clear_holiday((string) $row['date']);
            $cleared['desks']   += $result['desks'];
            $cleared['offsite'] += $result['offsite'];
            $cleared['failed']  += $result['failed'];
        }

        $parts = [];
        if ($cleared['desks'] > 0 || $cleared['offsite'] > 0) {
            $parts[] = 'Cleared ' . $cleared['desks'] . ' ' . ($cleared['desks'] === 1 ? 'desk booking' : 'desk bookings')
                . ' and ' . $cleared['offsite'] . ' ' . ($cleared['offsite'] === 1 ? 'off-site entry' : 'off-site entries')
                . ' from holiday dates.';
        }
        if ($cleared['failed'] > 0) {
            $parts[] = $cleared['failed'] . ' ' . ($cleared['failed'] === 1 ? 'desk booking' : 'desk bookings')
                . ' could not be removed because the desk calendar did not respond; try again from the Holidays page.';
        }

        if ($parts) {
            $message = implode(' ', $parts);

            if ($cleared['failed'] > 0) {
                $this->core->set_message_error($message);
            } else {
                $this->core->set_message_success($message);
            }
        }
    }

    /**
     * The frame for the two admin screens (1.13.5), in the redesigned modules'
     * look: a link back to the booking page, then SimpleCRUD's own heading as
     * the page title, then a line saying what the list is for.
     *
     * The back link replaces a cyan "<< Back" button (btn-info). Its href comes
     * from links['index'], resolved against the page the module is actually
     * on: it was once hardcoded to /desk-reservations, which 404s.
     *
     * SimpleCRUD's <h1> stays the page's one heading, so the intro and $extra
     * (the holiday generator) go in right after it, and only on the list: an
     * add, edit or delete screen has its own heading and gets the back link
     * alone. The list's title is the definition's page_title.
     */
    private function admin_screen(string $crud, string $intro, string $extra = ''): string
    {
        $back = '<a class="es_dr_backlink" href="' . htmlspecialchars((string) ($this->links['index'] ?? ''), ENT_QUOTES) . '">'
              . '<i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Desk Reservations</a>';

        $end = str_contains($crud, 'sc-list') ? strpos($crud, '</h1>') : false;
        if ($end !== false) {
            $after = '<p class="es_dr_intro">' . htmlspecialchars($intro, ENT_QUOTES) . '</p>' . $extra;
            $crud  = substr_replace($crud, $after, $end + strlen('</h1>'), 0);
        }

        return '<div class="es_dr_page es_dr_admin_page">' . $back . $crud . '</div>';
    }

    /**
     * The nine holidays that fall on a date a rule can work out.
     *
     * Verified against a published university calendar for 2024, 2025 and
     * 2026: all 27 observed dates come out of these rules exactly, weekend
     * shift included — July 4 2026 is a Saturday and both that calendar and
     * this say Friday July 3.
     *
     * WHAT IS DELIBERATELY ABSENT is the more interesting half. Many
     * employers bank a holiday or two into late December and pick the date
     * afresh each year; breaks, administrative leave and days tied to an
     * election move outright, and some do not even keep the same rule from
     * one year to the next — one may be observed on its own date one year
     * and banked into December the next, so even "does this one move?" is
     * not a fixed property of the holiday. A day tied to an election can
     * land in a different CALENDAR YEAR altogether.
     *
     * None of that is derivable. It is published annually and has to be typed
     * in, which is what the note under the generator says.
     *
     * @return array<string,string> holiday name => Y-m-d observed date
     */
    public function standard_holidays(int $year): array
    {
        $thanksgiving = strtotime("fourth thursday of november {$year}");

        return [
            "New Year's Day"         => $this->observed_date("{$year}-01-01"),
            'Martin Luther King Day' => date('Y-m-d', strtotime("third monday of january {$year}")),
            'Memorial Day'           => date('Y-m-d', strtotime("last monday of may {$year}")),
            'Juneteenth'             => $this->observed_date("{$year}-06-19"),
            'Independence Day'       => $this->observed_date("{$year}-07-04"),
            'Labor Day'              => date('Y-m-d', strtotime("first monday of september {$year}")),
            'Thanksgiving Day'       => date('Y-m-d', $thanksgiving),
            'Thanksgiving Holiday'   => date('Y-m-d', strtotime('+1 day', $thanksgiving)),
            'Christmas Day'          => $this->observed_date("{$year}-12-25"),
        ];
    }

    /**
     * A fixed-date holiday moves off the weekend: Saturday back to the Friday,
     * Sunday forward to the Monday.
     *
     * This matters here rather than being cosmetic. The booking grid only ever
     * draws Monday to Friday, so a holiday left on its Saturday would not
     * appear at all and the Friday people actually have off would stay
     * bookable.
     *
     * Note that this can cross a year boundary: Jan 1 2028 is a Saturday, so it
     * is observed Dec 31 2027. Generating a year can legitimately produce a
     * date outside it.
     */
    private function observed_date(string $ymd): string
    {
        $stamp = strtotime($ymd);

        return match ((int) date('N', $stamp)) {
            6       => date('Y-m-d', strtotime('-1 day', $stamp)),
            7       => date('Y-m-d', strtotime('+1 day', $stamp)),
            default => date('Y-m-d', $stamp),
        };
    }

    /**
     * One checkbox per standard holiday, name="holidays[]", ticked by
     * default — generate_standard_holidays() only adds what is still ticked
     * when the form comes back. Built by hand rather than through
     * Forms::checkboxes(): that builder's value attribute is single-quoted
     * and unescaped, and "New Year's Day" would close it early; attr()
     * (ENT_QUOTES) keeps the apostrophe inside the attribute, in both
     * directions, so the posted value is the name back exactly.
     */
    private function holiday_pick_fieldset(int $year): string
    {
        $out = "<fieldset class='es_dr_generator_pick'><legend>Holidays your office closes for</legend>\n";

        foreach (array_keys($this->standard_holidays($year)) as $name) {
            $escaped = self::attr($name);
            $out .= "<label class='es_dr_holiday_pick'>"
                  . "<input type=\"checkbox\" name=\"holidays[]\" value=\"{$escaped}\" checked=\"checked\"> {$escaped}"
                  . "</label>\n";
        }

        return $out . "</fieldset>\n";
    }

    /**
     * Year picker + one checkbox per standard holiday, above the holidays
     * list, and the standing note about what this cannot do for you.
     */
    private function holiday_generator_form(): string
    {
        $this_year = (int) date('Y');

        $years = [];
        //This year through three ahead. Backwards is pointless — a holiday that
        //has already passed cannot stop anyone booking a desk on it.
        for ($y = $this_year; $y <= $this_year + 3; $y++) {
            $years[$y] = $y;
        }

        $form = $this->select_drop('Year', 'holiday_year', $years, $this_year + 1, 'holiday_year');
        $picks = $this->holiday_pick_fieldset($this_year);

        return "
        <div class='es_dr_generator'>
            <h2 class='es_dr_generator_title'>Add the standard holidays</h2>
            <p>The nine holidays that always fall on a date that can be worked
               out. Untick any your office stays open for. Dates that fall on
               a weekend move back to the Friday or on to the Monday.</p>
            <form method='post' action='" . htmlspecialchars($this->links['holidays'], ENT_QUOTES) . "'>
                " . $this->csrf() . "
                " . $this->hidden('useclass', 'DeskReservations') . "
                " . $this->hidden('usemethod', 'generate_standard_holidays') . "
                {$form}
                {$picks}
                <button type='submit' class='btn btn-primary'>Add them</button>
            </form>
            <p class='es_dr_generator_note'>
                Nothing is overwritten and nothing is removed &mdash; only dates that
                are not on the list yet get added, so pressing this twice is safe.
            </p>
            <p class='es_dr_generator_note'>
                <strong>Add the rest by hand below.</strong> Holidays your
                organization sets each year &mdash; banked days, breaks,
                administrative leave &mdash; follow no rule.
            </p>
        </div>";
    }

    /**
     * Put whichever standard holidays for a year are not already live on the list.
     *
     * ONE ROW PER DATE, always. Three cases, and none of them can produce a
     * second row for a date that is already there:
     *
     *   already listed  -> left completely alone
     *   soft-deleted    -> that row is restored, not duplicated
     *   absent          -> inserted
     *
     * The middle case is why this reads the deleted ones too. SimpleCRUD
     * soft-deletes, so a removed holiday is still a row holding that date; a
     * blind "insert if no live row" would try to add a second one, and as of
     * 1.8 the unique index on `date` would reject it. Restoring is also what
     * the button says it does — you asked for the standard holidays, and this
     * is one of them.
     *
     * Pressing the button twice therefore changes nothing the second time,
     * which the database now guarantees independently of this method.
     */
    public function generate_standard_holidays($get = [], $post = []): bool
    {
        if (!$this->is_admin) {
            $this->core->post_save_action(
                null,
                'You do not have permission to change the holiday list.',
                $this->links['index']
            );

            return false;
        }

        $year = (int) ($post['holiday_year'] ?? date('Y'));

        //Guard rather than trust the posted value: it reaches strtotime() as a
        //year, and the select only ever offers four.
        if ($year < 2000 || $year > 2100) {
            $this->core->post_save_action(
                null,
                'That is not a year the holiday generator can work with.',
                $this->links['holidays']
            );

            return false;
        }

        $all = $this->standard_holidays($year);

        //Only the names actually ticked when the form came back, and only
        //ones this method itself offers — a stale form, or a posted name
        //that was never one of the nine, is dropped rather than trusted.
        $posted = is_array($post['holidays'] ?? null) ? $post['holidays'] : [];
        $chosen = array_values(array_intersect(array_keys($all), $posted));

        if (!$chosen) {
            $this->core->post_save_action(
                'No holidays were ticked, so nothing was added.',
                null,
                $this->links['holidays']
            );

            return true;
        }

        $added = [];
        $restored = [];
        $skipped = [];
        //Every date actually put on the list this pass, added or restored —
        //what clear_holiday() sweeps below. Not $skipped: a holiday already
        //listed was swept the first time it was added (or by rout_holidays()'
        //own sweep since), so sweeping it again on every later press of this
        //button would cost a query pair per skipped date for nothing.
        $done_dates = [];

        foreach ($chosen as $name) {
            $date = $all[$name];

            $label = date('M j', strtotime($date)) . ' ' . $name;

            //Deleted rows are read too, deliberately — see the note above.
            $existing = $this->db->select(
                "SELECT Deskreservations_holidays_id, deleted FROM Deskreservations_holidays WHERE date = :date",
                ['date' => $date],
                1
            );

            if ($existing && !$existing['deleted']) {
                $skipped[] = $label;
                continue;
            }

            if ($existing) {
                if ($this->db->update(
                    "UPDATE Deskreservations_holidays SET deleted = 0 WHERE Deskreservations_holidays_id = :id",
                    ['id' => (int) $existing['Deskreservations_holidays_id']]
                )) {
                    $restored[] = $label;
                    $done_dates[] = $date;
                }
                continue;
            }

            if ($this->db->insert(
                "INSERT INTO Deskreservations_holidays (`date`, `deleted`) VALUES (:date, 0)",
                ['date' => $date]
            )) {
                $added[] = $label;
                $done_dates[] = $date;
            }
        }

        $done = array_merge($added, $restored);

        $report = $done
            ? 'Added ' . count($done) . ' ' . (count($done) === 1 ? 'holiday' : 'holidays')
              . " for {$year}: " . htmlspecialchars(implode(', ', $done), ENT_QUOTES) . '.'
              . ($restored ? ' (' . count($restored) . ' previously removed and put back.)' : '')
              . ($skipped ? ' ' . count($skipped) . ' were already listed.' : '')
            : 'All ' . count($chosen) . ' ticked ' . (count($chosen) === 1 ? 'holiday' : 'holidays')
              . " for {$year} " . (count($chosen) === 1 ? 'was' : 'were') . ' already listed &mdash; nothing to add.';

        //A new or restored holiday wipes whatever is already sitting on that
        //date (Kevin, 2026-11-20): both desk bookings and off-site entries,
        //with no notice to the people affected — the admin sees the totals
        //right here.
        $cleared = ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        foreach ($done_dates as $date) {
            $result = $this->clear_holiday($date);
            $cleared['desks']   += $result['desks'];
            $cleared['offsite'] += $result['offsite'];
            $cleared['failed']  += $result['failed'];
        }

        if ($cleared['desks'] > 0 || $cleared['offsite'] > 0) {
            $report .= ' Cleared ' . $cleared['desks'] . ' ' . ($cleared['desks'] === 1 ? 'desk booking' : 'desk bookings')
                . ' and ' . $cleared['offsite'] . ' ' . ($cleared['offsite'] === 1 ? 'off-site entry' : 'off-site entries')
                . ' from those days.';
        }
        if ($cleared['failed'] > 0) {
            $report .= ' ' . $cleared['failed'] . ' ' . ($cleared['failed'] === 1 ? 'desk booking' : 'desk bookings')
                . ' could not be removed because the desk calendar did not respond; try again from the Holidays page.';
        }

        //post_save_action() rather than header()+exit: it hands the message to
        //Core::__destruct(), which stashes it in the session so it survives the
        //redirect, and it clears $_POST so a refresh on the landing page cannot
        //re-submit the form.
        $this->core->post_save_action($report, null, $this->links['holidays']);

        return true;
    }

    /**
     * A holiday's desk bookings and off-site entries, removed.
     *
     * Desk bookings go through delete() — same as a cancelled booking — so
     * each one's Google calendar event is cleared too; one whose calendar
     * delete fails stays and counts toward $failed, the same rule delete()'s
     * other callers already keep (never drop the row while its event
     * stands). Off-site entries are soft-deleted directly: they carry no
     * calendar event.
     *
     * Ownerless desk rows (user_id 0, no guest, submitter 0) are not shown
     * anywhere on the grid, so the same filter the grid and the booking
     * checks use (`user_id > 0 OR users_external_id > 0 OR
     * submitter_user_id > 0`) leaves them alone here too.
     *
     * A past date does nothing and answers zeros — history stays as it
     * happened. No notice is sent to anyone whose booking or entry this
     * removes (Kevin, 2026-11-20); the caller surfaces the totals to the
     * admin instead.
     *
     * Not a request handler — never add this to REQUEST_METHODS. Both
     * callers (generate_standard_holidays(), rout_holidays()'s sweep) are
     * already admin-gated before they reach it.
     *
     * @return array{desks: int, offsite: int, failed: int}
     */
    public function clear_holiday(string $date): array
    {
        if ($date < date('Y-m-d')) {
            return ['desks' => 0, 'offsite' => 0, 'failed' => 0];
        }

        $desks = 0;
        $failed = 0;

        $rows = $this->db->select(
            "SELECT DeskReservations_id, `date`, user_id, users_external_id, submitter_user_id FROM DeskReservations WHERE `date` = :date AND (user_id > 0 OR users_external_id > 0 OR submitter_user_id > 0)",
            ['date' => $date]
        ) ?: [];

        foreach ($rows as $row) {
            if ($this->delete((int) $row['DeskReservations_id'], null, $row)) {
                $desks++;
            } else {
                $failed++;
            }
        }

        $offsite = (int) ($this->db->select(
            "SELECT COUNT(*) AS c FROM DeskReservations_offsite WHERE `date` = :date AND deleted = 0",
            ['date' => $date],
            1
        )['c'] ?? 0);

        if ($offsite > 0) {
            $this->db->update(
                "UPDATE DeskReservations_offsite SET deleted = 1, desk_from = NULL, desk_to = NULL WHERE `date` = :date AND deleted = 0",
                ['date' => $date]
            );
        }

        return ['desks' => $desks, 'offsite' => $offsite, 'failed' => $failed];
    }

    /**
     * @param $sc_key
     * @param $temp
     * @param $get
     * @param $post
     * @return string
     */
    public function module_simplecrud($sc_key, $get, $post): string
    {
        
        $sc = new SimpleCRUD($this->core, $this->post);
        if (!isset($get['id'])) {
            $view = 'viewlist';
        } else {
            if (isset($this->url_array[2])) { //edit form
                if ($this->url_array[2] == $this->core->reserved_url_words['editform_marker']) {
                    $view = $this->core->reserved_url_words['editform_marker'];
                } elseif ($this->url_array[2] == $this->core->reserved_url_words['deleteform_marker']) {
                    $view = $this->core->reserved_url_words['deleteform_marker'];
                }
            } elseif ($this->url_array[1] == $this->core->reserved_url_words['addform_marker']) {
                $view = $this->core->reserved_url_words['addform_marker'];
                $get['id'] = null;
            } else {
                
                $view = 'view';
            }
        }
 
        $get['id'] = $get['id'] ?? null;
        return $sc->simplecrud($this->simplecrud_arr[$sc_key], $view, $get['id'], $this->post);
    }
    
    /*
     * getters
     * */
    
    public function get_current_date_range($this_unix_timestamp = null) {
    
        $this_unix_timestamp = $this_unix_timestamp ?? time();
        
        //get this pay period
        $first_week_startd = $this->get_this_week_range($this_unix_timestamp);
        $first_week_start = $first_week_startd['start'];
        $pay_period['week'] = $this->day_of_week_array_generator($first_week_start);
        $pay_period['datestart'] = $first_week_startd['start'];
        
        //now get pay period titles
        $pay_period['title'] = date("l M d, Y",strtotime("+1 day",$first_week_start)) . " - " . date("l M d, Y",strtotime("+5 days",$first_week_start));
        
        return $pay_period;
        
    }
    
    public function get_this_week_range($current_timestamp=null) {
    
        // get the current week start
        if($current_timestamp==='' || !isset($current_timestamp)) {
            $current_timestamp = time();
        }
        
        //week_navigator() posts this back from the rendered data-datestart, so
        //it arrives as a numeric string.
        $current_timestamp = (int) $current_timestamp;

        // if it's not Sunday (start of the week)
        if(date('D',$current_timestamp)<>'Sun') {
            // set it to this past Sunday
            //
            //The base matters. Without it strtotime() measures 'last sunday'
            //from time(), so this ignored the timestamp it was handed and
            //always answered about the CURRENT week. Nothing exercised that —
            //initial_week() passes time(), and every navigation step passes a
            //Sunday, which takes the branch below — but the argument was a lie
            //for any other input.
            $current_week_start = strtotime('last sunday', $current_timestamp);
        } else {
            // set it to midnight today, so a start date is a date rather than
            // whatever time of day the request happened to arrive
            $current_week_start = strtotime('today', $current_timestamp);
        }
        
        //Only 'start' is returned. There used to be an 'end' here as well,
        //computed on every call and read by nobody -- get_current_date_range()
        //is the sole caller and takes the start alone.
        return ['start'=>$current_week_start];
    }
    
    public function week_navigator($get = [], $post = []) {

        //The week now arrives with its bookings and their names drawn in, so
        //it is behind the same gate as everything else that shows them.
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }
        $post = $this->default_to_me($post);

        $now = $post['current_week_start'] ?? time();
        // get the direction ('previous' or 'next')
        $direction = $post['direction'] ?? 'next';
        $current_date = $this->get_this_week_range($now);

        //"Show" in the strip: straight to the week holding that date.
        $week_of = \DateTime::createFromFormat('!Y-m-d', (string) ($post['week_of'] ?? ''));
        if ($week_of && $week_of->format('Y-m-d') === $post['week_of']) {
            $new_week_start = $this->get_this_week_range($week_of->getTimestamp())['start'];
        } elseif($direction === 'next') {
            $new_week_start = strtotime('next sunday',$current_date['start']);
        } else { // else, set it to 'last Sunday'
            $new_week_start = strtotime('last sunday',$current_date['start']);
        }
    
        $date_range_array = $this->get_current_date_range($new_week_start);

        return $this->display_form_list($date_range_array, $post);
    }
    
    public function day_of_week_array_generator($week_start_date) {

        //get holidays
        //deleted = 0 matters as of 1.7. The holidays admin panel is a SimpleCRUD
        //screen and SimpleCRUD soft-deletes, so without this a holiday removed
        //through the panel disappeared from the list and went on blocking its
        //day in the grid forever, with nothing on screen to explain why.
        //Spelled the same way SimpleCRUD spells it, so the two always agree
        //about which rows are live.
        $holidays = $this->db->select("SELECT date FROM Deskreservations_holidays WHERE deleted = 0 AND date >= :start",['start'=>date("Y-m-d",$week_start_date)]);
        $dayoff = [];
        foreach ($holidays as $holiday) {
            $dayoff[] = $holiday['date'];
        }
        //dump($dayoff);
        $this_day = $week_start_date;
        for ($n=1;$n<7;$n++) {

            //if is a weekday, save it
            if(!in_array(date('D', $this_day),['Sat','Sun'])) {

               if(!in_array(date("Y-m-d",$this_day),$dayoff)) {
                   $return_array['days'][] = date("Y-m-d",$this_day);
               } else {
                   $return_array['days'][]['holiday'] = date("Y-m-d",$this_day);
               }
            }
            //add a day
            $this_day = strtotime("+1 DAY",$this_day);
        }
        return $return_array;
    }
    
    /** The week bar and the week's table, drawn together so the page needs no second request. */
    public function display_form_list($date_range = [], array $post = []): string
    {
        $temp['content'] = $date_range;
        $temp['table']   = $this->week_table($this->week_days((int) $date_range['datestart']), $post);

        return Templater::fill_template($this->module_path . '/assets/templates/desk-form.twig', null, $temp);
    }

    public function initial_week() {

        $date_range_array = $this->get_current_date_range(time());
        return $this->display_form_list($date_range_array, $this->default_to_me([]));
    }
    
    /**
     * The week the page is showing, as one table, in one request.
     *
     * The page used to fetch each day separately every 15 seconds — and, after
     * a week change, twice over — so an open tab sent up to ten requests per
     * 15 seconds. One request now, every 30 seconds and only while the tab is
     * visible (javascript.js). A stale screen costs at most a refused click:
     * add_room_reservation() decides who gets a desk.
     *
     * Posts `week_start`, the unix time the page rendered as data-datestart.
     * Answers JSON: {"table": "<html>"}, or {"signed_out": "<prompt html>"}.
     */
    public function get_week_ajax($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $post  = $this->default_to_me($post);
        $start = (int) ($post['week_start'] ?? 0);

        return $this->json([
            'table' => $this->week_table($this->week_days($start > 0 ? $start : time()), $post),
            'strip' => $this->upcoming_strip($post),
        ]);
    }

    /** JSON as the page reads it: names and "·" left as they are. */
    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Monday to Friday of the week holding $timestamp.
     *
     * @return list<array{date: string, holiday: bool}>
     */
    public function week_days(int $timestamp): array
    {
        $start = $this->get_this_week_range($timestamp)['start'];
        $days  = [];

        foreach ($this->day_of_week_array_generator($start)['days'] ?? [] as $day) {
            $days[] = is_array($day)
                ? ['date' => $day['holiday'], 'holiday' => true]
                : ['date' => $day, 'holiday' => false];
        }

        return $days;
    }

    /**
     * Whom the grid is drawn for: a staff member, or a guest named by email.
     *
     * @return array{0: array{type: string, id: mixed}, 1: string} who, and a note to show
     */
    private function viewer(array $post): array
    {
        if (isset($post['user_other_email']) && trim($post['user_other_email']) > '') {

            //they exist: view the week as this guest
            if ($extuser = $this->extUserObj->get_user_by_email($post['user_other_email'])) {
                return [['type' => 'external', 'id' => $extuser[0]['users_external_id']], ''];
            }

            //They don't exist yet; booking a desk for them creates them. Until
            //then the grid is drawn for the staff member. Escaped: user-typed
            //text, and autoescape is off framework-wide.
            $safe_email = htmlspecialchars((string) $post['user_other_email'], ENT_QUOTES);

            return [
                ['type' => 'internal', 'id' => $post['user_id'] ?? null],
                "<p class='es_dr_message es_dr_message_info'>There is no guest with the email {$safe_email} yet. Booking a desk for them adds them.</p>",
            ];
        }

        return [['type' => 'internal', 'id' => $post['user_id'] ?? null], ''];
    }

    /**
     * The week as a table (1.11.0): desks down the side, days across the top.
     *
     * One table rather than five stacked day panels, so a desk's week reads
     * along one row and the whole week fits on about one screen. It is a real
     * <table> with row and column headers, and role="grid": javascript.js gives
     * it ONE tab stop and moves between cells with the arrow keys, where the
     * five panels had up to 95 tab stops. On a phone, CSS shows one day's
     * column at a time and day buttons choose which.
     *
     * Reads the week in three queries — desks, the viewer's assigned desk, the
     * week's bookings — not three per day.
     *
     * @param list<array{date: string, holiday: bool}> $days
     */
    public function week_table(array $days, array $post, ?array $message = null): string
    {
        [$reservingfor, $note] = $this->viewer($post);

        $today = date('Y-m-d');
        $open  = array_values(array_filter($days, fn ($d) => !$d['holiday']));

        // gather all desks
        $desks_db = $this->db->select("SELECT DRd.* FROM DeskReservations_desks DRd WHERE DRd.deleted=0 ORDER BY room_number,desk_number ",[]);

        //The assigned desk of the person the grid is drawn for. A guest has
        //none; this used to fall back to the SIGNED-IN user's desk, so anyone
        //with an assigned desk saw every desk unavailable for their guest.
        $mydesk = null;
        if ($reservingfor['type'] === 'internal' && (int) $reservingfor['id'] > 0) {
            $row = $this->db->select("SELECT DRd.* FROM DeskReservations_desks DRd WHERE DRd.user_id=:user_id AND DRd.deleted=0 ",["user_id"=>(int) $reservingfor['id']],1);
            $mydesk = $row['DeskReservations_desks_id'] ?? null;
        }

        /*
         * This was a three-table join with no join condition —
         * `FROM DeskReservations dr, users usr, users_external xu` and an OR
         * across them — so each booking came back once per staff or guest row,
         * and an empty users_external would have emptied every day. Names come
         * from person_name().
         *
         * What the join did do, by accident, was hide bookings that belong to
         * nobody: nine rows from 2022-23 with submitter 0 and neither a user
         * nor a guest. They are excluded on purpose now. A row with a
         * submitter and user_id 0 is NOT nobody's — thirteen of them, the
         * latest May 2026, booked with nobody picked in the user dropdown —
         * so they still hold their desk, as they did under the join.
         *
         * Oldest first, and the first booking of a desk wins below, so a
         * double-booked desk shows whoever took it first rather than whichever
         * row the database happened to return last.
         */
        $bookings = [];
        if ($open) {
            $res = $this->db->select("
                SELECT dr.date, dr.DeskReservations_desks_id, dr.user_id, dr.users_external_id, dr.submitter_user_id
                FROM DeskReservations dr
                WHERE dr.date BETWEEN :from AND :to
                  AND (dr.user_id > 0 OR dr.users_external_id > 0 OR dr.submitter_user_id > 0)
                ORDER BY dr.DeskReservations_id"
                ,['from' => $open[0]['date'], 'to' => end($open)['date']]);

            foreach ($res as $reserve) {
                $desk_id = (int) $reserve['DeskReservations_desks_id'];
                if (isset($bookings[$reserve['date']][$desk_id])) {
                    continue;
                }
                $external = (int) ($reserve['users_external_id'] ?? 0) > 0;
                $holder   = (int) ($reserve['user_id'] ?? 0) ?: (int) $reserve['submitter_user_id'];

                $bookings[$reserve['date']][$desk_id] = [
                    'user_id'           => $external ? null : $holder,
                    'users_external_id' => $external ? (int) $reserve['users_external_id'] : null,
                    'name'              => $external
                        ? $this->person_name(null, (int) $reserve['users_external_id']) . ' (guest)'
                        : $this->person_name($holder),
                ];
            }
        }

        //Off-Site (1.14.0): the week's entries, one read, for the row under the
        //desks and for the hours a desk cell shows when its holder is both.
        $off = $open ? (new OffSite($this->db))->week($open[0]['date'], end($open)['date']) : [];
        $me  = (int) ($this->session['user']['user_id'] ?? 0);

        //the column headers
        $columns = [];
        foreach ($days as $i => $day) {
            $columns[$i] = [
                'col'     => $i + 1,
                'date'    => $day['date'],
                'short'   => date('D M j', strtotime($day['date'])),
                'long'    => date('l, F j', strtotime($day['date'])),
                'weekday' => date('l', strtotime($day['date'])),
                'holiday' => $day['holiday'],
                'today'   => $day['date'] === $today,
                'past'    => $day['date'] < $today,
                'free'    => 0,
            ];
        }

        //one row per desk, one cell per day
        $rows = [];
        $first = null;
        foreach ($desks_db as $desk) {
            $row = $this->desk_row($desk);
            foreach ($columns as $i => $col) {
                if ($col['holiday']) {
                    $row['cells'][] = ['holiday' => true, 'col' => $col['col']];
                    continue;
                }
                $cell = $this->desk_view($desk, $bookings[$col['date']] ?? [], $reservingfor, $mydesk, $col['past'], $col['date']);
                //the holder is off-site that day too: their desk hours, shown and spoken
                $holder = $bookings[$col['date']][(int) $desk['DeskReservations_desks_id']]['user_id'] ?? null;
                $away   = $holder ? ($off[$col['date']][(int) $holder] ?? null) : null;
                if ($away && $away['desk_from'] && $away['desk_to']) {
                    $cell['hours']      = htmlspecialchars(OffSite::hours_short($away['desk_from'], $away['desk_to']), ENT_QUOTES);
                    $cell['hours_long'] = htmlspecialchars(', at the desk ' . OffSite::hours_long($away['desk_from'], $away['desk_to']), ENT_QUOTES);
                }
                $cell['col']  = $col['col'];
                $cell['day']  = $col['long'];
                $cell['desk'] = $row['name'];
                if ($cell['state'] === 'free' && !$col['past']) {
                    $columns[$i]['free']++;
                }
                //The table's one tab stop, until javascript.js takes over: the
                //first desk that can be pressed.
                if ($first === null && $cell['bookable']) {
                    $first = true;
                    $cell['tabstop'] = true;
                }
                $row['cells'][] = $cell;
            }
            $rows[] = $row;
        }

        //The Off-Site row: plain text, printed autoescaped by the template.
        $offsite_row = [];
        foreach ($columns as $col) {
            if ($col['holiday']) {
                $offsite_row[] = ['holiday' => true, 'col' => $col['col']];
                continue;
            }

            $list   = $off[$col['date']] ?? [];
            $mine   = isset($list[$me]);
            $count  = count($list);
            $others = array_values(array_filter(array_keys($list), fn ($u) => $u !== $me));
            $names  = implode(', ', array_map(fn ($u) => explode(' ', $this->person_name((int) $u))[0], $others));

            $state = match (true) {
                $mine         => 'off-you',
                $count > 0    => 'off-some',
                $col['past']  => 'off-none',
                default       => 'off-add',
            };
            $short = match ($state) {
                'off-you'  => 'You',
                'off-some' => "{$count} off-site",
                'off-none' => 'None',
                default    => 'Add',
            };
            //Label in name (WCAG 2.5.3): the visible short word is inside the
            //accessible name, the same before+short+after pattern desk cells
            //use, rather than a separate full sentence that duplicates it.
            $before = "{$col['long']}, Off-Site: ";
            $after  = match ($state) {
                //Only you off-site: the place is spoken here, since the
                //visible place (cell.names) is aria-hidden and otherwise
                //never read (1.14.0 review). With others, say how many —
                //"1 other", not "1 others".
                'off-you'  => ($others
                        ? ', with ' . count($others) . (count($others) === 1 ? ' other' : ' others')
                        : ', at ' . $list[$me]['location'])
                    . ($col['past'] ? '.' : '. Select to see or change.'),
                'off-some' => $col['past'] ? '.' : '. Select to see who, or add yourself.',
                'off-none' => '.',
                default    => '. Select to add yourself.',
            };

            $offsite_row[] = [
                'col'       => $col['col'],
                'date'      => $col['date'],
                'state'     => $state,
                'short'     => $short,
                //yours shows your place; others' show their first names
                'names'     => $mine && !$others ? $list[$me]['location'] : ($mine ? '+ ' . count($others) . ' more' : $names),
                'before'    => $before,
                'after'     => $after,
                'pressable' => $state !== 'off-none',
                'past'      => $col['past'],
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/week-table.twig', null, [
            'columns'    => $columns,
            'rows'       => $rows,
            'plan'       => $this->floor_plan($desks_db, $rows, $columns),
            'desk_count' => count($rows),
            'note'       => $note,
            'message'    => $message['text'] ?? null,
            'message_type' => $message['type'] ?? null,
            //the day a phone shows first: today, else the first day still to come
            'show_col'   => $this->first_open_column($columns),
            'offsite'    => $offsite_row,
        ]);
    }

    /**
     * The floor plan (1.16.0): the site's own picture from Settings, and each
     * desk drawn where it was placed on it. Positions are stored in percent of
     * the picture's width (x, w) and height (y, h); the svg's viewBox is 100
     * wide and 100 x ratio tall, so y and h are scaled by the ratio here, and
     * the unscaled percents go to the editor as data-x … data-h. A desk with
     * no position is not drawn and is named in the text version.
     *
     * Each desk carries its state for every column of the week (data-s1 …
     * data-s5), so javascript.js can show any day without asking the server.
     * With no picture, 'image' is '' and the template draws no plan.
     */
    private function floor_plan(array $desks_db, array $rows, array $columns): array
    {
        $image   = (string) (Settings::get($this->core, self::PLAN_IMAGE) ?? '');
        $ratio   = (float) (Settings::get($this->core, self::PLAN_RATIO) ?? 0);
        $ratio   = $ratio > 0 ? $ratio : 0.75;
        $alt     = (string) (Settings::get($this->core, self::PLAN_ALT) ?? '');
        $caption = (string) (Settings::get($this->core, self::PLAN_CAPTION) ?? '');
        $text    = (string) (Settings::get($this->core, self::PLAN_TEXT) ?? '');

        $rows_by_id = [];
        foreach ($rows as $row) {
            $rows_by_id[(int) $row['id']] = $row;
        }

        $desks = $placed = $unplaced = [];
        //a desk's position in the Desks list (ORDER BY room_number,
        //desk_number), placed or not — the editor uses it (1.16.1) to insert
        //a desk unplaced during a session where it belongs, not at the end.
        $rank = 0;
        foreach ($desks_db as $desk) {
            $id    = (int) $desk['DeskReservations_desks_id'];
            $label = FloorPlan::label((string) $desk['room_number'], (string) $desk['desk_number']);

            $pos = [];
            foreach (['x', 'y', 'w', 'h'] as $k) {
                $v = $desk['plan_' . $k] ?? null;
                $pos[$k] = is_numeric($v) ? (float) $v : null;
            }
            if (in_array(null, $pos, true)) {
                $unplaced[] = ['id' => $id, 'label' => $label['text'], 'long' => $label['long'], 'rank' => $rank];
                $rank++;
                continue;
            }
            $placed[] = ['id' => $id, 'label' => $label['text']] + $pos;

            $row = $rows_by_id[$id] ?? null;
            $states = [];
            foreach ($columns as $i => $col) {
                $cell = $row['cells'][$i] ?? null;
                $states[$col['col']] = !empty($cell['holiday']) ? 'closed' : ($cell['state'] ?? 'free');
            }

            $desks[] = [
                'id'     => $id,
                'label'  => $label['text'],
                'long'   => $label['long'],
                'rank'   => $rank,
                //viewBox units: x and w as stored, y and h times the ratio
                'x' => $pos['x'], 'y' => round($pos['y'] * $ratio, 3),
                'w' => $pos['w'], 'h' => round($pos['h'] * $ratio, 3),
                //percent of the picture, for the editor
                'px' => $pos['x'], 'py' => $pos['y'], 'pw' => $pos['w'], 'ph' => $pos['h'],
                'states' => $states,
            ];
            $rank++;
        }

        $unplaced_labels = array_column($unplaced, 'label');
        $unplaced_line   = FloorPlan::unplaced_line($unplaced_labels);

        //An admin's own written text (1.16.1) still gets the generated "Not
        //on the plan" line for whichever desks are not placed right now,
        //worked out fresh here, so a desk added later is never silently
        //missing from it — unless their text already ends with that
        //identical line, which would otherwise double it. Nothing is
        //appended when every desk is placed.
        if ($text !== '') {
            $display_text = ($unplaced_line !== '' && !str_ends_with($text, $unplaced_line))
                ? rtrim($text) . "\n" . $unplaced_line
                : $text;
        } else {
            $display_text = FloorPlan::text($placed, $unplaced_labels);
        }

        return [
            'image'       => $image,
            'ratio'       => $ratio,
            'height'      => round(100 * $ratio, 3),
            'alt'         => $alt,
            'caption'     => $caption,
            'text'        => $display_text,
            //what is stored, for the editor: '' when the text is written for you
            'text_set'    => $text,
            'desks'       => $desks,
            'unplaced'    => $unplaced,
            'can_arrange' => (bool) $this->is_admin,
        ];
    }

    /** The column a phone opens on: today if open, else the next open day, else the first. */
    private function first_open_column(array $columns): int
    {
        foreach ($columns as $col) {
            if (!$col['holiday'] && !$col['past']) {
                return $col['col'];
            }
        }

        return $columns[0]['col'] ?? 1;
    }

    /**
     * What a click answers: the outcome, and the week redrawn around it.
     * JSON {"message": {"text", "type"}, "table": "<html>"}.
     */
    /** The week the page is showing, as posted with a click; 0 when it said nothing. */
    private int $answer_week = 0;

    private function booking_answer(?array $message, array $view_post, ?string $date): string
    {
        $date = $date ?: date('Y-m-d');
        //The week on screen, when the page said which: a Cancel in the strip
        //can be for a date in another week, and redrawing THAT week would put
        //the wrong days under the week bar.
        $ts = $this->answer_week ?: (strtotime($date) ?: time());

        return $this->json([
            'message' => $message,
            'date'    => $date,
            'table'   => $this->week_table($this->week_days($ts), $view_post, $message),
            'strip'   => $this->upcoming_strip($view_post),
        ]);
    }
    
    
    /**
     * A desk's row header: its name, what it has, whose it is, and its note.
     * Said once per row rather than in every cell.
     */
    private function desk_row(array $desk): array
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $id = (int) $desk['DeskReservations_desks_id'];

        //What the desk has, as words for screen readers and icons for the eye.
        $features = [];
        if (!empty($desk['standing_desk'])) {
            $features[] = ['icon' => 'fa-solid fa-person', 'text' => 'standing desk'];
        }
        $monitors = (int) ($desk['number_of_monitors'] ?? 0);
        if ($monitors > 0) {
            $features[] = ['icon' => 'fa-solid fa-tv', 'text' => $monitors === 1 ? '1 monitor' : "{$monitors} monitors", 'count' => $monitors > 1 ? $monitors : null];
        }
        if (!empty($desk['has_desktop_computer'])) {
            $features[] = ['icon' => 'fa-solid fa-computer-speaker', 'text' => 'desktop computer'];
        }
        if (!empty($desk['can_reserve_whole_office'])) {
            $features[] = ['icon' => 'fa-solid fa-house-user', 'text' => 'whole office can be booked'];
        }

        $owner = (int) ($desk['user_id'] ?? 0);

        return [
            'id'         => $id,
            'name'       => $e(trim($desk['room_number'] . '-' . $desk['desk_number'])),
            'owner'      => $owner > 0 ? $e($this->person_name($owner)) : '',
            'features'   => array_map(fn ($f) => ['icon' => $f['icon'], 'text' => $e($f['text']), 'count' => $f['count'] ?? null], $features),
            'comment'    => trim((string) ($desk['comments'] ?? '')) !== '' ? $e(trim($desk['comments'])) : '',
            'comment_id' => 'es_dr_note_' . $id,
            'cells'      => [],
        ];
    }

    /**
     * One desk on one day, as the person the grid is drawn for sees it.
     *
     * Exactly one state, each drawn differently AND named in words:
     *
     *   free         bookable                       "Free"
     *   mine         booked for this person         ✓ {name}
     *   taken        booked by someone else         {name}
     *   assigned-in  someone's assigned desk, in    "In office"
     *   assigned     someone's assigned desk, out   "Not in"
     *   unavailable  free, but this person has an assigned desk elsewhere
     *
     * The cell shows a short word; the button's accessible name says the
     * whole thing, with the visible word inside it (WCAG 2.5.3): `before` +
     * `short` + `after`, prefixed by the day and desk.
     *
     * A past day keeps the state and loses the action.
     */
    private function desk_view(array $desk, array $reservations, array $reservingfor, $mydesk, bool $past, string $date): array
    {
        $id    = (int) $desk['DeskReservations_desks_id'];
        $owner = (int) ($desk['user_id'] ?? 0);
        $held  = $reservations[$id] ?? null;

        $is_mine = $held && ($reservingfor['type'] === 'external'
            ? (int) $held['users_external_id'] === (int) $reservingfor['id']
            : $held['user_id'] !== null && (int) $held['user_id'] === (int) $reservingfor['id']);

        $owner_name = $owner > 0 ? $this->person_name($owner) : '';

        if ($held && $is_mine) {
            [$state, $before, $short] = ['mine', 'Booked for ', $held['name']];
        } elseif ($held && $owner > 0 && (int) $held['user_id'] === $owner) {
            [$state, $before, $short] = ['assigned-in', $owner_name . ', ', 'In office'];
        } elseif ($held) {
            [$state, $before, $short] = ['taken', 'Booked by ', $held['name']];
        } elseif ($owner > 0 && !($reservingfor['type'] === 'internal' && (int) $reservingfor['id'] === $owner)) {
            [$state, $before, $short] = ['assigned', 'Assigned to ' . $owner_name . ', ', 'Not in'];
        } elseif ($mydesk && (int) $mydesk !== $id) {
            [$state, $before, $short] = ['unavailable', '', 'Not available'];
        } else {
            [$state, $before, $short] = ['free', '', 'Free'];
        }

        $bookable = !$past && in_array($state, ['free', 'mine'], true);

        $after = match (true) {
            $state === 'unavailable'     => ': they have an assigned desk.',
            !$bookable                   => '.',
            $state === 'mine'            => '. Select to cancel.',
            default                      => '. Select to book.',
        };

        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);

        return [
            'id'       => $id,
            'date'     => $date,
            'state'    => $state,
            'short'    => $e($short),
            'before'   => $e($before),
            'after'    => $e($after),
            //the whole thing in one string, for tests and for anything that
            //wants it as text
            'status'   => $e($before . $short),
            'action'   => $state === 'mine' ? 'cancel' : 'book',
            'bookable' => $bookable,
            'past'     => $past,
        ];
    }

    /** @var array<string,string> names looked up this request */
    private array $names = [];

    /** A person's display name: staff by user id, or a guest by external id. */
    private function person_name(?int $user_id, ?int $users_external_id = null): string
    {
        $key = $users_external_id ? "x{$users_external_id}" : "u{$user_id}";

        if (!isset($this->names[$key])) {
            if ($users_external_id) {
                $u = $this->extUserObj->get_user($users_external_id);
                $name = $u['username'] ?? '';
            } else {
                $u = $user_id ? $this->userObj->get_user($user_id) : [];
                $name = trim(($u['user_first'] ?? '') . ' ' . ($u['user_last'] ?? ''));
            }
            $this->names[$key] = $name !== '' ? $name : 'someone';
        }

        return $this->names[$key];
    }

    /**
     * @param array $wrap_temp
     * @return string
     */
    public function get_admin_wrapper(array $wrap_temp): string
    {
        
        $temp = $wrap_temp;
        
        
        
        return Templater::fill_template($this->module_path . '/assets/templates/page_dashboard.twig', null, $temp);
    }
    
    public function get_reservation($DeskReservations_id=null, $date=null,$user_id=null,$users_external_id=null): array|bool {
        if(isset($DeskReservations_id)) {
            if($entry = $this->db->select('SELECT DR.*, DRd.*, DR.user_id as user_id FROM DeskReservations DR LEFT JOIN DeskReservations_desks DRd on DR.DeskReservations_desks_id = DRd.DeskReservations_desks_id WHERE DR.DeskReservations_id=:DeskReservations_id ',["DeskReservations_id"=>$DeskReservations_id])) {
                return $entry;
            }
        } elseif(isset($users_external_id)) {
            if($entry = $this->db->select('SELECT DR.*, DRd.*, DR.user_id as user_id FROM DeskReservations DR LEFT JOIN DeskReservations_desks DRd on DR.DeskReservations_desks_id = DRd.DeskReservations_desks_id WHERE DR.date=:date AND DR.users_external_id=:users_external_id ',["date"=>$date,"users_external_id"=>$users_external_id])) {
                return $entry;
            }
        } else {
            if($entry = $this->db->select('SELECT DR.*, DRd.*, DR.user_id as user_id FROM DeskReservations DR LEFT JOIN DeskReservations_desks DRd on DR.DeskReservations_desks_id = DRd.DeskReservations_desks_id WHERE DR.date=:date AND DR.user_id=:user_id ',["user_id"=>$user_id,"date"=>$date])) {
                return $entry;
            }
        }
        
        return false;
        
    }
    
    /* buttons
    array(2) {
  [0]=>
  string(10) "2023-05-12"
  [1]=>
  string(2) "28"
}
    */
    
    public function create_title($desk_reservation_array) {
        
        // get user info
        if(isset($desk_reservation_array['users_external_id']) && trim($desk_reservation_array['users_external_id'])>'') {
            $user = $this->extUserObj->get_user($desk_reservation_array['users_external_id']);
            $name = $user['username'];
            $extra = ' [external]';
        } else {
            $user = $this->userObj->get_user($desk_reservation_array['user_id']);
            $name = $user['user_first']." ".strtoupper(substr($user['user_last'],0,1));
            $extra = '';
        }
        
        // get desk info
        $desk= $this->db->select("SELECT * FROM DeskReservations_desks WHERE DeskReservations_desks_id=:desk_id",["desk_id"=>$desk_reservation_array['deskreservations_desks_id']],1);
        
        $title = "$name ({$desk['room_number']}-{$desk['desk_number']})$extra";
        
        return $title;
    }
    
    /*
     * get current events for the asset reservation calendar
     * */
    public function calendar_events_get(): array
    {
        //No calendar set (1.16.1): there is nothing to ask Google for.
        if ($this->google_cal_id === '') {
            return [];
        }

        // Get the API client and construct the service object.
        $current_events = $this->google_obj->get_calendar_events($this->google_cal_id);
        $events = [];
        foreach ($current_events as $k => $ev_obj) {
            
            if (isset($ev_obj->start->dateTime)) {
                $events[$k]['title'] = $ev_obj->summary;
                $events[$k]['from_time'] = $ev_obj->start->dateTime;
                $events[$k]['to_time'] = $ev_obj->end->dateTime;
                $events[$k]['id'] = $ev_obj->id;
            }
        }
        //dump($current_events);
        return $events;
    }
    
    /*
     * get this event on Google Calendar 
     * */
    public function calendar_event_get($event_id): array
    {
        //No calendar set (1.16.1): there is nothing to ask Google for.
        if ($this->google_cal_id === '') {
            return [];
        }

        // Get the API client and construct the service object.
        $ev_obj = $this->google_obj->get_calendar_event($this->google_cal_id,$event_id);
        $events = [];
        if (isset($ev_obj->start->dateTime)) {
            $events['title'] = $ev_obj->summary;
            $events['from_time'] = $ev_obj->start->dateTime;
            $events['to_time'] = $ev_obj->end->dateTime;
            $events['id'] = $ev_obj->id;
        }
        return $events;
    }
    
    /*
     * delete this event on Google Calendar 
     * */
    public function calendar_event_delete($google_event_id=null): bool
    {
        //164 bookings from 2021-24 were saved with no event id. There is
        //nothing on the calendar to remove, so there is nothing to wait for
        //before removing the row.
        //...and a claim token is a booking whose request died before its
        //event was made (see claim_desk()).
        if (trim((string) $google_event_id) === '' || str_starts_with((string) $google_event_id, self::CLAIM_PREFIX)) {
            return true;
        }

        //No calendar set (1.16.0): bookings carry no event, and one made back
        //when there was a calendar cannot be reached without its id, so there
        //is nothing to wait for before removing the row.
        if ($this->google_cal_id === '') {
            return true;
        }

        //delete_calendar_event() catches only Google_Service_Exception; an
        //expired token throws something else.
        try {
            return $this->google_obj->delete_calendar_event($this->google_cal_id, $google_event_id);
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['DeskReservations' => 'calendar_event_delete', 'google_api_error' => $e->getMessage()]));

            return false;
        }
    }
    
    /*
     * setters
     * */
    
    /*
     * set this event on Google Calendar
     * */
    /**
     * @return string|false the new event's id, or false when Google refused
     */
    public function calendar_event_set(string $from_date, string $to_date, ?string $description=null, $location=null, array $custom_info_array = []): string|false
    {
        //No calendar set (1.16.0): the booking is saved with no event. '' is
        //not false, so add_room_reservation() goes on and saves it.
        if ($this->google_cal_id === '') {
            return '';
        }

        $description = $description ?? $this->default_event_description();

        $title = $this->create_title($custom_info_array);

        //GoogleAPI::set_event() never returns false: a refused insert or an
        //expired token THROWS. Uncaught, that killed the AJAX request, and the
        //click showed nothing at all. Caught here so add_room_reservation()
        //can say the booking failed.
        try {
            // insert into google calendar, with allday set to true
            $event = $this->google_obj->set_event($this->google_cal_id, $title, $from_date, $to_date, $description, $location, $custom_info_array, 1);
        } catch (\Throwable $e) {
            $this->core->logger(serialize(['DeskReservations' => 'calendar_event_set', 'google_api_error' => $e->getMessage()]));

            return false;
        }

        return $event ?: false;
    }
    
    /*
     * update this event on Google Calendar 
     * */
    public function calendar_event_update(string $from_date, string $to_date, ?string $description=null, $location=null, array $custom_info_array = [])
    {
        if ($this->google_cal_id === '') {
            return;
        }

        $description = $description ?? $this->default_event_description();
        $event_id = $custom_info_array['google_calendar_id'];
        
        $title = $this->create_title($custom_info_array);
        
        $ev = $this->calendar_event_get($event_id);
        if(count($ev)>0) {
            // Get the API client and construct the service object.
            $this->google_obj->update_event($this->google_cal_id,$event_id, $title, $from_date, $to_date, $description, $location, $custom_info_array);
        }
    }
    
    /** What a calendar event says when its caller gives no description. */
    private function default_event_description(): string
    {
        return 'Booked through Desk Reservations on ' . ($this->core->site['site_name'] ?? 'this site') . '.';
    }

    /**
     * The Google calendar desk bookings are copied to (1.16.0): the Settings
     * screen's value, else config['api']['reservations_calendar_id'], else ''
     * (no calendar: bookings are saved with no event).
     */
    public function calendar_id(): string
    {
        $set = trim((string) \estuaries\Settings::get($this->core, self::CALENDAR_SETTING));
        if ($set !== '') {
            return $set;
        }

        return $this->config_calendar_id();
    }

    /** The /config/config.php fallback calendar, or ''. */
    private function config_calendar_id(): string
    {
        return trim((string) ($this->core->config['api']['reservations_calendar_id'] ?? ''));
    }

    /**
     * @param array $user_roles
     */
    public function set_roles(array $user_roles)
    {

        /*
         * The `$user_roles = $user_roles ?? $this->core->session[...]` that
         * used to sit here was UNREACHABLE, and worse than unreachable: it
         * read like a guard. The parameter is typed `array`, so PHP rejects
         * null before this body runs, and an empty array is not null so ??
         * never yields the right-hand side. Callers guard at the call site
         * instead — see the constructor.
         */

        // matches up system role ids with module roles
        $rolestocheck = $this->module_config['roles'];

        //are you an admin?
        $this->is_admin = Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Desk Reservations] Admin']]);

        //are you a type manager?
        $this->is_user = Authentication::is_allowed($user_roles, [1, 2, $rolestocheck['[Desk Reservations] User']]);

        if ($this->is_admin) {
            $this->roles['is_admin'] = true;
        }
        if ($this->is_user) {
            $this->roles['is_user'] = true;
        }
    }
    
    public function add_room_reservation($get = [],$post=[]) {

        //Anyone signed in may book or cancel for a colleague — that is what the
        //"Who is this reservation for?" picker is for, by decision 2026-10-16 —
        //so the only gate is being signed in. The constructor's
        //authenticator_roles_redirect() is not one: on an ajax post it sets a
        //401 header and returns, and this method ran for anonymous visitors.
        //JSON like every other answer here, which is what the page reads.
        if (!$this->signed_in()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $post = $this->default_to_me($post);
        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));

        $message = ['text'=>null,'type'=>null];
        $post['submitter_user_id'] = $this->session['user']['user_id'];
        $post['users_external_id'] = null;
        $posted['type'] = null;
        $posted['id'] = null;
        $posted['deskreservations_desks_id'] = $post['deskreservations_desks_id'] ?? null;
        $posted['user_id'] = $post['user_id'] ?? null;

        if(isset($post['user_other_email']) && trim($post['user_other_email'])>'') {

            $extuser = $this->extUserObj->process($post['user_other_name'],$post['user_other_email']);
            $post['users_external_id'] = $extuser['users_external_id'];
            $post['user_id'] = null;
            $posted['user_other_email'] = $post['user_other_email'];
            $posted['users_external_id'] = $extuser['users_external_id'];
            
        } else {
            $posted['user_id'] = $post['user_id'];
        }

        //get info about this desk
        if(!$this_desk = $this->db->select("SELECT * FROM DeskReservations_desks WHERE DeskReservations_desks_id=:DeskReservations_desks_id",['DeskReservations_desks_id'=>$post['deskreservations_desks_id']],1)) {

            //This used to call dump(), which is var_dump AND die — so a desk id
            //that no longer resolves answered the click with a raw variable
            //dump instead of a day panel, and killed the request where it
            //stood. Reachable from any stale tab: the page re-polls every 15
            //seconds and holds desk ids from whenever it was last rendered.
            //
            //Every other outcome in this method leaves through the same
            //re-rendered form carrying a message, so this one does too.
            $message['text'] = 'That desk could not be found. Reload the page and try again.';
            $message['type'] = 'error';

            return $this->booking_answer($message, $posted, null);
        }
    
        $date = (string) ($post['date'] ?? '');
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        //The page greys out past days; nothing stopped a request from
        //booking or cancelling one anyway. History stays as it happened —
        //the Camper badge reads it.
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < date('Y-m-d')) {
            return $this->booking_answer(
                ['text' => 'That day has passed, so its bookings can no longer be changed.', 'type' => 'error'], $posted, $parsed ? $date : null);
        }

        $want_add = isset($post['add_reservation']) && $post['add_reservation'] <> '';
        $clicked  = (int) $post['deskreservations_desks_id'];

        //this person's bookings for the day, before anything changes
        $mine = $this->get_reservation(null, $date, $post['user_id'], $post['users_external_id']) ?: [];
        $holding_this = array_values(array_filter($mine, fn ($r) => (int) $r['DeskReservations_id'] > 0 && (int) $r['DeskReservations_desks_id'] === $clicked));

        if (!$want_add) {

            //A click on a desk you hold gives it up.
            foreach ($holding_this as $rs) {
                if (!$this->delete($rs['DeskReservations_id'], null, $rs)) {
                    $removal_failed = true;
                }
            }

            if (!empty($removal_failed)) {
                $message = ['text' => 'Reservation Not Removed: the desk calendar did not respond. Try again in a minute.', 'type' => 'error'];
            } elseif ($holding_this) {
                $message = ['text' => 'Reservation Removed', 'type' => 'success'];
                //no desk left that day: an off-site entry keeps its place, loses its hours
                if (!$post['users_external_id'] && count($mine) === count($holding_this)) {
                    (new OffSite($this->db))->set_desk_hours((int) $post['user_id'], $date, null, null);
                }
            } else {
                $message = ['text' => 'That booking had already been removed.', 'type' => 'info'];
            }

            return $this->booking_answer($message, $posted, $date);
        }

        //A stale screen can offer a desk they already hold. Nothing to do,
        //and deleting and re-adding it (as this used to) moved its calendar
        //event for no reason.
        if ($holding_this) {
            return $this->booking_answer(
                ['text' => 'That desk is already booked for them.', 'type' => 'info'], $this->posted_for($post, $posted), $date);
        }

        //Every rule the page applies by greying a desk out, applied here,
        //before anything is touched — so a refusal changes nothing.
        if ($refusal = $this->booking_refusal($this_desk, $post, $date)) {
            return $this->booking_answer(['text' => $refusal, 'type' => 'error'], $posted, $date);
        }

        //Off-Site that day too (1.14.0): they say when they will be at the
        //desk before anything is claimed. Staff only; a guest is never off-site.
        $hours = null;
        if (!$post['users_external_id'] && (int) $post['user_id'] > 0
            && ($away = (new OffSite($this->db))->entry((int) $post['user_id'], $date))) {
            $sent = isset($post['desk_from']) || isset($post['desk_to']);

            //Moving desks, or taking the second desk of a whole office, on a
            //day they are already off-site: hours are saved only while a desk
            //is held that day, so a saved pair means they already answered
            //this. Keep them rather than re-asking (Kevin, 2026-11-20).
            //Posted hours still win over saved ones.
            if (!$sent && $away['desk_from'] && $away['desk_to']) {
                $hours = [$away['desk_from'], $away['desk_to']];
            } else {
                $problem = OffSite::hours_problem($post['desk_from'] ?? null, $post['desk_to'] ?? null);
                if ($problem !== null) {
                    return $this->json(['need_hours' => Templater::fill_template($this->module_path . '/assets/templates/offsite-hours.twig', null, [
                        'desk_id'   => (int) $this_desk['DeskReservations_desks_id'],
                        'desk'      => trim($this_desk['room_number'] . '-' . $this_desk['desk_number']),
                        'date'      => $date,
                        'long'      => date('l, F j', strtotime($date)),
                        'where'     => $away['location'],
                        'is_me'     => (int) $post['user_id'] === (int) $this->session['user']['user_id'],
                        'name'      => $this->person_name((int) $post['user_id']),
                        'desk_from' => OffSite::time_value($post['desk_from'] ?? null) ?? OffSite::DEFAULT_FROM,
                        'desk_to'   => OffSite::time_value($post['desk_to'] ?? null) ?? OffSite::DEFAULT_TO,
                        'error'     => $sent ? $problem : null,
                    ])]);
                }
                $hours = [OffSite::time_value($post['desk_from']), OffSite::time_value($post['desk_to'])];
            }
        }

        //Claim the desk. The unique index on (date, desk) is what makes this
        //first-come: of two simultaneous claims the database keeps one.
        if (!$claim_id = $this->claim_desk($post, $date)) {
            return $this->booking_answer(
                ['text' => 'Someone else booked that desk a moment ago. Pick another one.', 'type' => 'error'], $posted, $date);
        }

        //Only the winner gets a calendar event.
        //=== false: with no calendar set the answer is '', and the booking
        //is saved with no event (1.16.0)
        if (($google_calendar_id = $this->calendar_event_set($date, $date, '', null, $post)) === false) {
            $this->release_claim($claim_id, null);

            return $this->booking_answer(
                ['text' => 'Reservation Failed: the desk calendar did not respond, so nothing was booked. Try again in a minute.', 'type' => 'error'], $posted, $date);
        }

        $this->db->update(
            "UPDATE DeskReservations SET google_calendar_id = :google_calendar_id WHERE DeskReservations_id = :id",
            ['google_calendar_id' => $google_calendar_id, 'id' => $claim_id]
        );

        //A new desk replaces the day's other bookings, except the other desk
        //of an office that can be booked whole — holding both is the point.
        foreach ($mine as $res) {
            $whole_office = $res['can_reserve_whole_office'] > 0 && $res['room_number'] === $this_desk['room_number'];

            if (!$whole_office && !$this->delete($res['DeskReservations_id'], null, $res)) {
                $removal_failed = true;
            }
        }

        //The old booking still stands, so undo the new one rather than leave
        //this person holding two desks.
        if (!empty($removal_failed)) {
            $this->release_claim($claim_id, $google_calendar_id);

            return $this->booking_answer(
                ['text' => 'Nothing Changed: the desk calendar did not respond, so your earlier booking could not be moved. Try again in a minute.', 'type' => 'error'], $posted, $date);
        }

        if ($hours) {
            (new OffSite($this->db))->set_desk_hours((int) $post['user_id'], $date, $hours[0], $hours[1]);
        }

        $message = ['text' => 'Reservation Saved', 'type' => 'success'];
        $posted = $this->posted_for($post, $posted);

        return $this->booking_answer($message, $posted, $date);

    }

    /** The day panel's idea of whom it is drawn for, after a booking. */
    private function posted_for(array $post, array $posted): array
    {
        if ($post['users_external_id']) {
            $posted['type'] = 'external';
            $posted['id'] = $post['users_external_id'];
            $posted['user_id'] = null;
        } else {
            $posted['type'] = 'internal';
            $posted['id'] = $post['user_id'];
            $posted['user_id'] = $post['user_id'];
        }

        return $posted;
    }

    /**
     * Why this desk cannot be booked for this person on this day, or null.
     *
     * The same rules week_table() draws as a desk that cannot be pressed, which until
     * 1.10.4 were the ONLY place they existed: a request could book a holiday,
     * a removed desk, someone's assigned desk, or a desk already taken.
     */
    private function booking_refusal(array $desk, array $post, string $date): ?string
    {
        if (!empty($desk['deleted'])) {
            return 'That desk is no longer in use.';
        }

        if ($this->db->select(
            "SELECT 1 FROM Deskreservations_holidays WHERE deleted = 0 AND date = :date",
            ['date' => $date]
        )) {
            return 'The office is closed that day.';
        }

        $owner = (int) ($desk['user_id'] ?? 0);
        $for   = (int) ($post['user_id'] ?? 0);

        //An assigned desk is its owner's to book, and nobody else's.
        if ($owner > 0 && ($post['users_external_id'] || $for !== $owner)) {
            return 'That desk is assigned to someone else.';
        }

        //Someone with an assigned desk books that one ("you greedy thing", as
        //the old day panel put it).
        if (!$post['users_external_id'] && $for > 0 && $owner !== $for) {
            $own = $this->db->select(
                "SELECT DeskReservations_desks_id FROM DeskReservations_desks WHERE user_id = :for AND deleted = 0",
                ['for' => $for]
            );
            if ($own) {
                return 'They have an assigned desk, so that is the one to book.';
            }
        }

        //Taken already. A stale screen is the common way here; the unique
        //index catches the rest. Same filter as the day panel, so a desk is
        //taken here exactly when it is drawn as taken.
        if ($this->db->select(
            "SELECT 1 FROM DeskReservations
             WHERE date = :date AND DeskReservations_desks_id = :desk
               AND (user_id > 0 OR users_external_id > 0 OR submitter_user_id > 0)",
            ['date' => $date, 'desk' => (int) $desk['DeskReservations_desks_id']]
        )) {
            return 'Someone else booked that desk a moment ago. Pick another one.';
        }

        return null;
    }

    /**
     * Take the desk for the day, or learn that someone else has it.
     *
     * INSERT IGNORE against the unique (date, desk) index: of two simultaneous
     * claims the database keeps one and quietly drops the other. Quietly
     * matters — a plain INSERT would raise a duplicate-key error, which DB
     * records and Core shows the loser as a red "Database Error" banner on
     * their next page.
     *
     * LAST_INSERT_ID() cannot say which happened: an ignored insert leaves it
     * at whatever this connection inserted last. So the claim carries a token
     * of its own in google_calendar_id, and is ours only if a row with that
     * token is there to be read back. The calendar event id replaces it.
     *
     * @return int|false the new row's id, or false when the desk was taken
     */
    private function claim_desk(array $post, string $date): int|false
    {
        $token = self::CLAIM_PREFIX . bin2hex(random_bytes(8));

        $this->db->insert(
            "INSERT IGNORE INTO DeskReservations (`date`, `submitter_user_id`, `user_id`, `users_external_id`, `DeskReservations_desks_id`, `google_calendar_id`)
             VALUES (:date, :submitter_user_id, :user_id, :users_external_id, :desk, :token)",
            [
                'date'              => $date,
                'submitter_user_id' => $post['submitter_user_id'],
                'user_id'           => $post['user_id'],
                'users_external_id' => $post['users_external_id'],
                'desk'              => (int) $post['deskreservations_desks_id'],
                'token'             => $token,
            ]
        );

        $row = $this->db->select(
            "SELECT DeskReservations_id FROM DeskReservations WHERE google_calendar_id = :token",
            ['token' => $token],
            1
        );

        return !empty($row['DeskReservations_id']) ? (int) $row['DeskReservations_id'] : false;
    }

    /**
     * Undo a claim that could not be completed. The row goes whatever the
     * calendar says, so the desk is free again; an event left behind is logged.
     */
    private function release_claim(int $claim_id, ?string $google_calendar_id): void
    {
        if ($google_calendar_id !== null && !$this->calendar_event_delete($google_calendar_id)) {
            $this->core->logger(serialize([
                'DeskReservations' => 'release_claim',
                'orphaned_calendar_event' => $google_calendar_id,
            ]));
        }

        $this->db->delete(
            "DELETE FROM DeskReservations WHERE DeskReservations_id = :id",
            ['id' => $claim_id]
        );
    }

    /*
     * workers
     * */
    
    /**
     * @param null $these_user_roles
     * @param array $my_user_roles
     * @param bool $render_index
     * @return bool|string
     */
    public function is_allowed(array $these_user_roles = [], array $my_user_roles = []): bool
    {

        //An empty allow-list is a refusal, not a free pass. Note that
        //Authentication::is_allowed() takes the opposite view — it returns true
        //when handed an empty list — which is why this guard has to come first
        //rather than being delegated.
        if (!$these_user_roles) {
            return false;
        }

        return Authentication::is_allowed($my_user_roles, $these_user_roles);
    }

    /**
     * Is a person signed in? The gate for the booking handlers.
     *
     * Reads the top-level user_roles, the copy the constructor's set_roles()
     * reads and the one a webhook clears to act as nobody.
     */
    /**
     * Nobody picked in "Who is this reservation for?" means the booking is for
     * the person signed in.
     *
     * The dropdown starts on the signed-in user, but it can be cleared, and
     * then it posts ''. That was saved as user_id 0: a desk held on the
     * calendar by nobody, which the day panel and the dashboard widget could not
     * show as anyone's and the person who booked it could not cancel as their
     * own. Thirteen of them by May 2026; the 1.10.3 migration hands those to
     * their submitter.
     *
     * A guest email wins over this — it is a booking for someone else — so the
     * default applies only when there is none.
     */
    private function default_to_me(array $post): array
    {
        if (empty($post['user_id']) && trim((string) ($post['user_other_email'] ?? '')) === '') {
            $post['user_id'] = $this->session['user']['user_id'];
        }

        return $post;
    }

    private function signed_in(): bool
    {
        return $this->is_allowed([3], $this->session['user_roles'] ?? [])
            && !empty($this->session['user']['user_id']);
    }
    
    /**
     * Upcoming bookings, today onward, soonest first — what the "Your
     * bookings" strip and the dashboard widget list (1.12.0).
     *
     * $who is viewer()'s answer: a staff member's own bookings, or a guest's.
     * $with_my_guests adds the guests a staff member booked, which the widget
     * shows and the strip does not (the strip's Cancel acts as the person the
     * grid is drawn for, and a guest's booking is not theirs to cancel).
     *
     * Replaces get_my_reservations_list(), whose WHERE re-tested its own LEFT
     * JOINs — a booking whose person was missing from `users` vanished — and
     * which formatted the date as "Oct 16" for a list read out of context.
     *
     * @return array{rows: list<array>, more: bool}
     */
    public function upcoming_bookings(array $who, bool $with_my_guests = false, int $limit = 8): array
    {
        $id = (int) ($who['id'] ?? 0);
        if ($id <= 0) {
            return ['rows' => [], 'more' => false];
        }

        if ($who['type'] === 'external') {
            $match = 'dr.users_external_id = :who';
            $bind  = ['who' => $id];
        } else {
            $match = $with_my_guests
                ? '(dr.user_id = :who OR (dr.users_external_id > 0 AND dr.submitter_user_id = :booker))'
                : 'dr.user_id = :who';
            $bind  = $with_my_guests ? ['who' => $id, 'booker' => $id] : ['who' => $id];
        }

        //LIMIT cannot be bound; it is an int this method was handed. One more
        //than shown, to know whether there are more.
        $rows = $this->db->select(
            "SELECT dr.DeskReservations_id, dr.date, dr.user_id, dr.users_external_id,
                    d.DeskReservations_desks_id, d.room_number, d.desk_number
             FROM DeskReservations dr
             JOIN DeskReservations_desks d ON d.DeskReservations_desks_id = dr.DeskReservations_desks_id
             WHERE dr.date >= :today AND {$match}
             ORDER BY dr.date, d.room_number, d.desk_number
             LIMIT " . ((int) $limit + 1),
            ['today' => date('Y-m-d')] + $bind
        ) ?: [];

        $more = count($rows) > $limit;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $out = [];

        foreach (array_slice($rows, 0, $limit) as $r) {
            $guest = (int) ($r['users_external_id'] ?? 0) > 0 && $who['type'] !== 'external';
            $out[] = [
                'date'    => $r['date'],
                'short'   => date('D M j', strtotime($r['date'])),
                'long'    => date('l, F j', strtotime($r['date'])),
                'today'   => $r['date'] === date('Y-m-d'),
                'desk_id' => (int) $r['DeskReservations_desks_id'],
                'desk'    => $e(trim($r['room_number'] . '-' . $r['desk_number'])),
                //a guest this person booked, named so the line is not mistaken for theirs
                'guest'   => $guest ? $e($this->person_name(null, (int) $r['users_external_id'])) : '',
            ];
        }

        return ['rows' => $out, 'more' => $more];
    }

    /**
     * "Your bookings" above the week: the upcoming bookings of whoever the
     * grid is drawn for, each with Show (jump the table to it) and Cancel.
     * Sent with every week answer, so it never disagrees with the table.
     */
    public function upcoming_strip(array $post): string
    {
        [$who] = $this->viewer($post);
        $me = (int) ($this->session['user']['user_id'] ?? 0);

        $is_me = $who['type'] === 'internal' && (int) $who['id'] === $me;
        $name  = $who['type'] === 'external'
            ? $this->person_name(null, (int) $who['id'])
            : $this->person_name((int) $who['id']);

        $list = $this->upcoming_bookings($who);

        return Templater::fill_template($this->module_path . '/assets/templates/upcoming.twig', null, [
            'title' => $is_me ? 'Your upcoming bookings' : 'Upcoming bookings for ' . htmlspecialchars($name, ENT_QUOTES),
            'rows'  => $list['rows'],
            'more'  => $list['more'],
            //"Your report" (1.15.0); Reports always shows the signed-in person their own
            'report_url' => $this->links['reports'] ?? '',
        ]);
    }

    /* =========================================================================
     * REPORTS (1.15.0)
     * =========================================================================
     * How full the office is and how often each person is in or off-site.
     * Spec docs/superpowers/specs/2026-11-20-desk-reservations-reports-design.md;
     * the numbers are Reports'. An admin sees the office or anyone; everyone
     * else always gets their own report (Reports::filters() decides), and both
     * list handlers check that again for themselves, since PostRouter reaches
     * them by name.
     * ---------------------------------------------------------------------- */

    /** The teal, yellow and navy of the module's palette (styles.css). */
    private const REPORT_COLORS = ['in' => '#1A607A', 'offsite' => '#C99A00', 'desk' => '#084359'];

    /** clean_html() strips class attributes, so the PDF's table and heading layout is declared here (docs/architecture/exports.md, "Layout for a module's PDF"). */
    private const REPORT_PDF_CSS = 'table{border-collapse:collapse;width:100%;font-size:10pt} th,td{border-bottom:1px solid #d5e3e7;padding:3px 6px;text-align:left} h2{font-size:12pt;margin:14pt 0 4pt}';

    /** The Reports page: the filters, the headline tiles, the charts and a list. */
    public function rout_reports($get = [], $post = []): string
    {
        $this->set_area_flag('reports');

        return $this->get_admin_wrapper(['content' => $this->reports_content($this->get)]);
    }

    /** The page's content, unwrapped: the seam ReportsPageTest renders. */
    public function reports_content(array $get): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $f      = $this->report_filters($get);
        $office = $f['person'] === 0;
        $me     = (int) $this->session['user']['user_id'];
        $report = $office ? $this->reports()->office($f, $this->report_name()) : $this->reports()->person($f, $f['person']);
        $list   = $office ? $this->people_list() : $this->days_list();
        $carry  = ['from' => $f['from'], 'to' => $f['to'], 'person' => $f['person']];
        $query  = '?' . http_build_query($carry);

        $presets = [];
        $fy      = \estuaries\FiscalYear::label(\estuaries\FiscalYear::start_month($this->core->site));
        foreach (Reports::PRESETS as $key => $label) {
            $presets[] = [
                'label'   => in_array($key, ['fy', 'last_fy'], true) ? "{$label} ({$fy})" : $label,
                'href'    => '?' . http_build_query(['preset' => $key, 'person' => $f['person']]),
                'current' => $key === $f['preset'],
            ];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/content-reports.twig', null, [
            'f'            => $f,
            'presets'      => $presets,
            'is_admin'     => $this->is_admin,
            'staff'        => $this->is_admin
                ? $this->userObj->user_drop($f['person'] ?: null, 'Person', 'person', null, select_id: 'es_dr_rep_person', alternate_no_select_label: 'Whole office')
                : '',
            'who'          => $office ? 'The whole office' : ($f['person'] === $me ? 'Your report' : $this->person_name($f['person'])),
            'through_text' => $report['office_days'] > 0
                ? 'through ' . date('l, F j, Y', strtotime($f['through']))
                : 'No office days in this range yet.',
            'report'       => $report,
            'busiest'      => $office && $report['busiest'] ? date('D M j, Y', strtotime($report['busiest']['date'])) : '',
            'charts'       => $office ? $this->office_charts($report, $f['by']) : $this->person_charts($report, $f['by']),
            'csv_href'     => ($this->links['reports_csv'] ?? '') . $query,
            'pdf_href'     => ($this->links['reports_pdf'] ?? '') . $query,
            'index_href'   => $this->links['index'] ?? '',
            'list_title'   => $office ? 'People' : 'Day by day',
            'search_box'   => $list->search_box('', $office ? 'Search people' : 'Search days', $carry),
            'list_target'  => $list->target(),
            'list_html'    => $this->reports_table($office ? 'people' : 'days', $get),
            'note'         => $f['note'],
        ]);
    }

    /** The people list's fragment, for its live search, sort and pager. Admins only. */
    public function ajax_reports_people($get = [], $post = []): string
    {
        if (!$this->signed_in() || !$this->is_admin) {
            return '<p class="es_dr_message es_dr_message_error">Reports for the whole office are for Desk Reservations admins.</p>';
        }

        return $this->reports_table('people', (array) $post);
    }

    /** The day-by-day list's fragment. report_filters() keeps anyone but an admin to their own days. */
    public function ajax_reports_days($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        return $this->reports_table('days', (array) $post);
    }

    private function reports(): Reports
    {
        return new Reports($this->db);
    }

    /** Reports' name callback: staff by user id, a guest by external id. */
    private function report_name(): callable
    {
        return fn (int $u, ?int $g) => $g ? $this->person_name(null, $g) : $this->person_name($u);
    }

    /** What a request asked for, made safe: a range, and the office or one person. */
    private function report_filters(array $src): array
    {
        return $this->reports()->filters(
            $src,
            new \DateTimeImmutable('today'),
            $this->is_admin,
            (int) ($this->session['user']['user_id'] ?? 0),
            \estuaries\FiscalYear::start_month($this->core->site)
        );
    }

    private function people_list(): \estuaries\ListView
    {
        return new \estuaries\ListView(__CLASS__, 'ajax_reports_people', 'es_dr_rep_people',
            ['name' => 'Name', 'days_in' => 'Days in', 'offsite' => 'Off-site', 'guests_booked' => 'Guest bookings'],
            'days_in', 'desc', 25, 'people');
    }

    private function days_list(): \estuaries\ListView
    {
        return new \estuaries\ListView(__CLASS__, 'ajax_reports_days', 'es_dr_rep_days',
            ['date' => 'Date', 'desk' => 'Desk', 'place' => 'Off-site', 'hours' => 'Desk hours'],
            'date', 'desc', 25, 'days');
    }

    /**
     * The people table (the office) or the day-by-day table (a person), as
     * the ListView fragment both the page and its handler draw. The filters
     * are worked out again from $src, which carries from, to and person.
     */
    private function reports_table(string $kind, array $src): string
    {
        $f     = $this->report_filters($src);
        $carry = ['from' => $f['from'], 'to' => $f['to'], 'person' => $f['person']];

        if ($kind === 'people') {
            $list  = $this->people_list();
            $o     = $this->reports()->office($f, $this->report_name());
            $staff = $o['people'];
            foreach ($staff as &$r) {
                $r['href'] = $r['user_id'] > 0 ? '?' . http_build_query(['person' => $r['user_id'], 'from' => $f['from'], 'to' => $f['to']]) : '';
            }
            unset($r);
            //The Guests line is windowed, sorted and paged separately from
            //staff, so a search or sort can never move it off the end — it
            //is appended after staff, on the last page only.
            $window = $list->window($staff, $src,
                static fn (array $r): array => [$r['name']],
                [
                    'name'          => static fn (array $r) => (string) $r['name'],
                    'days_in'       => static fn (array $r) => (int) $r['days_in'],
                    'offsite'       => static fn (array $r) => (int) ($r['offsite'] ?? -1),
                    'guests_booked' => static fn (array $r) => (int) ($r['guests_booked'] ?? -1),
                ],
                'user_id');
            $rows = $window['rows'];
            //Only when there is nothing being searched for, or the search
            //term would itself match the word "Guests" — otherwise a search
            //matching no staff still showed a Guests row, and the template's
            //own "Nothing matched that…" empty state never got a chance.
            $q = $window['state']['q'];
            if ($o['guests'] > 0 && $window['state']['page'] >= $window['state']['pages']
                && (!\estuaries\Search::has_terms($q) || \estuaries\Search::matches($q, ['Guests']))) {
                $rows[] = ['user_id' => 0, 'name' => 'Guests', 'days_in' => $o['guests'], 'offsite' => null, 'guests_booked' => null, 'href' => ''];
            }
        } else {
            $list = $this->days_list();
            $rows = [];
            foreach ($this->reports()->person($f, $f['person'])['days'] as $d) {
                $rows[] = $d + ['id' => (int) str_replace('-', '', $d['date'])];
            }
            $window = $list->window($rows, $src,
                static fn (array $r): array => [$r['label'], $r['desk'], $r['place']],
                [
                    'date'  => static fn (array $r) => $r['date'],
                    'desk'  => static fn (array $r) => (string) ($r['desk'] ?? ''),
                    'place' => static fn (array $r) => (string) ($r['place'] ?? ''),
                    'hours' => static fn (array $r) => (string) ($r['hours'] ?? ''),
                ],
                'id');
            $rows = $window['rows'];
        }

        return Templater::fill_template($this->module_path . '/assets/templates/reports-table.twig', null, [
            'kind'     => $kind,
            'rows'     => $rows,
            'list'     => $list->controls($window['state'], $carry),
            'searched' => \estuaries\Search::has_terms($window['state']['q']),
        ]);
    }

    /** One bar chart's data, as reports.js draws it. */
    private static function chart(array $labels, array $series, bool $horizontal = false, string $suffix = ''): array
    {
        return ['type' => 'bar', 'horizontal' => $horizontal, 'stacked' => count($series) > 1,
                'suffix' => $suffix, 'labels' => array_values($labels), 'series' => $series];
    }

    /** The office's four charts, each with the same numbers as a table. */
    private function office_charts(array $o, string $by): array
    {
        $period = $by === 'week' ? 'week' : 'month';
        $teal   = self::REPORT_COLORS['in'];

        return [
            [
                'title' => "Desks in use, by {$period}",
                'chart' => self::chart(array_column($o['by_period'], 'label'), [['name' => 'Desks in use', 'values' => array_column($o['by_period'], 'avg'), 'color' => $teal]]),
                'head'  => [ucfirst($period), 'Average desks', 'Office days'],
                'rows'  => array_map(static fn ($p) => [$p['label'], $p['avg'], $p['days']], $o['by_period']),
            ],
            [
                'title' => 'Busy weekdays',
                'chart' => self::chart(array_column($o['by_weekday'], 'label'), [['name' => 'Desks in use', 'values' => array_column($o['by_weekday'], 'avg'), 'color' => $teal]]),
                'head'  => ['Day', 'Average desks'],
                'rows'  => array_map(static fn ($w) => [$w['label'], $w['avg']], $o['by_weekday']),
            ],
            [
                'title' => 'Desk use',
                'tall'  => true,
                'chart' => self::chart(array_column($o['by_desk'], 'desk'), [['name' => 'Share of office days', 'values' => array_column($o['by_desk'], 'pct'), 'color' => self::REPORT_COLORS['desk']]], true, '%'),
                'head'  => ['Desk', 'Days booked', 'Share of office days'],
                'rows'  => array_map(static fn ($d) => [$d['desk'], $d['days'], $d['pct'] . '%'], $o['by_desk']),
            ],
            [
                'title' => "Off-site days, by {$period}",
                'chart' => self::chart(array_column($o['offsite_by_period'], 'label'), [['name' => 'Off-site person-days', 'values' => array_column($o['offsite_by_period'], 'count'), 'color' => self::REPORT_COLORS['offsite']]]),
                'head'  => [ucfirst($period), 'Off-site person-days'],
                'rows'  => array_map(static fn ($p) => [$p['label'], $p['count']], $o['offsite_by_period']),
            ],
        ];
    }

    /** A person's two charts: days in and off-site, stacked, by period and by weekday. */
    private function person_charts(array $p, string $by): array
    {
        $period  = $by === 'week' ? 'week' : 'month';
        $stacked = fn (array $set) => self::chart(array_column($set, 'label'), [
            ['name' => 'In the office', 'values' => array_column($set, 'in'), 'color' => self::REPORT_COLORS['in']],
            ['name' => 'Off-site', 'values' => array_column($set, 'offsite'), 'color' => self::REPORT_COLORS['offsite']],
        ]);
        $rows = static fn (array $set) => array_map(static fn ($r) => [$r['label'], $r['in'], $r['offsite']], $set);

        return [
            ['title' => "Days in and off-site, by {$period}", 'chart' => $stacked($p['by_period']), 'head' => [ucfirst($period), 'In the office', 'Off-site'], 'rows' => $rows($p['by_period'])],
            ['title' => 'Weekday pattern', 'chart' => $stacked($p['by_weekday']), 'head' => ['Day', 'In the office', 'Off-site'], 'rows' => $rows($p['by_weekday'])],
        ];
    }

    /* ---------------------------------------------------------------------
     * The downloads (1.15.0): a CSV of the rows, and a PDF with the charts.
     * Both routes are reached by name (rout_reports_csv / rout_reports_pdf,
     * loader() links them as reports_csv / reports_pdf) and make their own
     * sign-in check, since the module is instantiated straight from the URL.
     * report_filters() keeps anyone but an admin to their own report; the
     * note it would show on the page is not shown here, there being no page
     * to show it on. reports_csv_body() and reports_pdf_html() are the test
     * seams — pure functions of $get back to a filename/body or a
     * title/html/meta — and the two routes do nothing but call them and send
     * the result.
     * -------------------------------------------------------------------- */

    /** A download of the CSV, or the sign-in prompt. */
    public function rout_reports_csv($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $csv = $this->reports_csv_body($this->get);

        Export::send($csv['body'], $csv['filename'], 'text/csv; charset=UTF-8');
    }

    /** A download of the PDF, or the sign-in prompt. */
    public function rout_reports_pdf($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $pdf   = $this->reports_pdf_html($this->get);
        $bytes = Export::to_pdf($pdf['title'], $pdf['html'], $pdf['meta'], ['css' => self::REPORT_PDF_CSS]);

        Export::send($bytes, Export::filename($pdf['title'], 'pdf'), Export::PDF_MIME);
    }

    /**
     * The CSV's bytes (BOM, header, one row per booking or off-site entry)
     * and its filename: desk-reservations-{office, or the person's name,
     * lower-cased and slugged}-{from}-to-{through}.csv.
     *
     * @return array{filename: string, body: string}
     */
    public function reports_csv_body(array $get): array
    {
        $f    = $this->report_filters($get);
        $body = Reports::csv(Reports::CSV_HEADER, $this->reports()->csv_rows($f, $this->report_name()));
        $who  = $f['person'] === 0 ? 'office' : self::slug($this->person_name($f['person']), $f['person']);

        return ['filename' => "desk-reservations-{$who}-{$f['from']}-to-{$f['through']}.csv", 'body' => $body];
    }

    /**
     * The PDF's title, body HTML (reports-pdf.twig: the headline numbers,
     * each chart as a PNG with its table, then the people or day-by-day
     * table) and the meta lines Export prints under the title.
     *
     * The charts are Task 4's own office_charts()/person_charts() data —
     * the same numbers as the page's tables — turned into a PNG each rather
     * than re-derived.
     *
     * @return array{title: string, html: string, meta: array<string,string>}
     */
    public function reports_pdf_html(array $get): array
    {
        $f      = $this->report_filters($get);
        $office = $f['person'] === 0;
        $report = $office ? $this->reports()->office($f, $this->report_name()) : $this->reports()->person($f, $f['person']);
        $charts = $office ? $this->office_charts($report, $f['by']) : $this->person_charts($report, $f['by']);

        $pdf_charts = array_map(fn (array $c): array => $c + ['png' => base64_encode($this->chart_png($c['chart']))], $charts);

        $html = Templater::fill_template($this->module_path . '/assets/templates/reports-pdf.twig', null, [
            'headline' => $office ? self::office_headline($report) : self::person_headline($report),
            'charts'   => $pdf_charts,
            'table'    => $office ? $this->pdf_people_table($report) : self::pdf_days_table($report),
        ]);

        return [
            'title' => 'Desk Reservations report: ' . ($office ? 'The whole office' : $this->person_name($f['person'])),
            'html'  => $html,
            'meta'  => [
                'Range'     => date('M j, Y', strtotime($f['from'])) . ' – ' . date('M j, Y', strtotime($f['to'])),
                'Through'   => date('M j, Y', strtotime($f['through'])),
                'Generated' => date('M j, Y g:i A'),
            ],
        ];
    }

    /** One chart's PNG, from the same data the page's table shows — the hex colors turned into [r,g,b]. */
    private function chart_png(array $chart): string
    {
        $series = array_map(static fn (array $s): array => [
            'name' => $s['name'], 'values' => $s['values'], 'color' => self::hex_rgb((string) $s['color']),
        ], $chart['series']);

        return (new ReportChart())->bars($chart['labels'], $series, 640, 240, (bool) ($chart['horizontal'] ?? false));
    }

    /** '#RRGGBB' as [r, g, b]. */
    private static function hex_rgb(string $hex): array
    {
        sscanf($hex, '#%02x%02x%02x', $r, $g, $b);

        return [$r, $g, $b];
    }

    /** The office tiles, as label/value pairs, in the page's own words. */
    private static function office_headline(array $o): array
    {
        return [
            ['label' => 'Office days', 'value' => (string) $o['office_days']],
            ['label' => 'Desks in use', 'value' => "{$o['avg']} of {$o['desks']} ({$o['pct']}% on an average day)"],
            ['label' => 'Busiest day', 'value' => $o['busiest']
                ? $o['busiest']['count'] . ' desks on ' . date('D M j, Y', strtotime($o['busiest']['date']))
                : 'No desks booked'],
            ['label' => 'People in', 'value' => (string) $o['people_in']],
            ['label' => 'Off-site', 'value' => "{$o['offsite_days']} person-days"],
        ];
    }

    /** A person's tiles, as label/value pairs, in the page's own words. */
    private static function person_headline(array $p): array
    {
        return [
            ['label' => 'Days in', 'value' => "{$p['days_in']} ({$p['pct']}% of {$p['office_days']} office days)"],
            ['label' => 'Off-site', 'value' => "{$p['offsite_days']} days"],
            ['label' => 'Usual days', 'value' => $p['usual'] ? implode(', ', $p['usual']) : 'No regular days'],
            ['label' => 'Most-used desk', 'value' => $p['desk']
                ? "{$p['desk']['desk']} ({$p['desk']['days']} of {$p['days_in']} days)"
                : 'No desk booked'],
        ];
    }

    /** The whole people table, no pager — the Guests line only when there are any. */
    private function pdf_people_table(array $o): array
    {
        $rows = $o['people'];
        if ($o['guests'] > 0) {
            $rows[] = ['name' => 'Guests', 'days_in' => $o['guests'], 'offsite' => null, 'guests_booked' => null];
        }

        return [
            'title' => 'People',
            'head'  => ['Name', 'Days in', 'Off-site', 'Guest bookings'],
            'rows'  => array_map(static fn (array $r): array => [
                $r['name'], (string) $r['days_in'],
                $r['offsite'] === null ? '—' : (string) $r['offsite'],
                $r['guests_booked'] === null ? '—' : (string) $r['guests_booked'],
            ], $rows),
        ];
    }

    /** The whole day-by-day table, no pager. */
    private static function pdf_days_table(array $p): array
    {
        return [
            'title' => 'Day by day',
            'head'  => ['Date', 'Desk', 'Off-site', 'Desk hours'],
            'rows'  => array_map(static fn (array $d): array => [$d['label'], $d['desk'] ?: '—', $d['place'] ?: '—', $d['hours'] ?: '—'], $p['days']),
        ];
    }

    /**
     * Lower-cased and transliterated to ASCII first (the same transliteration
     * Export::filename() uses: "José" keeps its letters as "jose" rather than
     * losing them), then every run of characters that is still not a-z0-9
     * becomes one dash, with no leading or trailing one. A name that leaves
     * nothing behind (entirely non-Latin script, or empty) falls back to
     * person-{id} rather than a bare, double-dashed "desk-reservations--…".
     */
    private static function slug(string $s, int $id = 0): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        $slug  = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) ($ascii === false ? $s : $ascii))), '-');

        return $slug !== '' ? $slug : "person-{$id}";
    }

    /* =========================================================================
     * OFF-SITE (1.14.0)
     * =========================================================================
     * Where someone is on a day they are working but not at a desk. Spec
     * docs/superpowers/specs/2026-11-20-desk-reservations-offsite-design.md;
     * storage and rules in OffSite. Anyone signed in sees a day's list and
     * sets their own entry; only an admin sets or clears someone else's.
     * ---------------------------------------------------------------------- */

    /** The day panel, which javascript.js opens in the core modal. */
    public function offsite_panel($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->login_prompt();
        }

        $date = $this->offsite_day((string) ($post['date'] ?? ''));
        if ($date === null) {
            return '<p class="es_dr_message es_dr_message_error">That is not a day on the desk grid.</p>';
        }

        $for = $this->offsite_for($post);
        if ($for === null) {
            return '<p class="es_dr_message es_dr_message_error">That person could not be found.</p>';
        }

        return $this->offsite_panel_html($date, $for);
    }

    public function save_offsite($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));
        $me  = (int) $this->session['user']['user_id'];
        $for = $this->offsite_for($post);
        if ($for === null) {
            return $this->json(['message' => ['text' => 'That person could not be found.', 'type' => 'error']]);
        }
        $date     = (string) ($post['date'] ?? '');
        $location = OffSite::clean_location((string) ($post['location'] ?? ''));
        $day      = $this->offsite_day($date);
        $has_desk = $day !== null && $this->desk_on($for, $day) !== null;

        if ($refusal = $this->offsite_refusal($date, $location, $has_desk, $post['desk_from'] ?? null, $post['desk_to'] ?? null)) {
            //A day the panel can be drawn for gets the panel back with the
            //reason and what was typed; anything else is a plain message.
            if ($day !== null && $day >= date('Y-m-d')) {
                return $this->json(['panel' => $this->offsite_panel_html($day, $for, $refusal, [
                    'location' => $location, 'desk_from' => $post['desk_from'] ?? null, 'desk_to' => $post['desk_to'] ?? null,
                ])]);
            }

            return $this->json(['message' => ['text' => $refusal, 'type' => 'error']]);
        }

        $from = $has_desk ? OffSite::time_value($post['desk_from'] ?? null) : null;
        $to   = $has_desk ? OffSite::time_value($post['desk_to'] ?? null) : null;

        if (!(new OffSite($this->db))->save($for, $me, $date, $location, $from, $to)) {
            return $this->json(['message' => ['text' => 'That did not save. Try again in a minute.', 'type' => 'error']]);
        }

        $short = date('D M j', strtotime($date));
        $text  = $for === $me ? "Saved: off-site {$short}." : 'Saved for ' . $this->person_name($for) . ": off-site {$short}.";

        return $this->booking_answer(['text' => $text, 'type' => 'success'], $this->default_to_me($post), $date);
    }

    public function remove_offsite($get = [], $post = []): string
    {
        if (!$this->signed_in()) {
            return $this->json(['signed_out' => $this->login_prompt()]);
        }

        $this->answer_week = max(0, (int) ($post['week_start'] ?? 0));
        $me  = (int) $this->session['user']['user_id'];
        $for = $this->offsite_for($post);
        if ($for === null) {
            return $this->json(['message' => ['text' => 'That person could not be found.', 'type' => 'error']]);
        }
        $date = (string) ($post['date'] ?? '');
        $day  = $this->offsite_day($date);

        if ($day === null) {
            return $this->json(['message' => ['text' => 'That is not a day on the desk grid.', 'type' => 'error']]);
        }
        if ($day < date('Y-m-d')) {
            return $this->json(['message' => ['text' => 'That day has passed, so it can no longer be changed.', 'type' => 'error']]);
        }

        (new OffSite($this->db))->remove($for, $day);

        $text = $for === $me ? 'Removed. Your desk booking, if any, stays.' : 'Removed ' . $this->person_name($for) . "'s off-site entry.";

        return $this->booking_answer(['text' => $text, 'type' => 'success'], $this->default_to_me($post), $day);
    }

    /**
     * Whose entry a request is about: the caller's own, unless an admin names
     * someone. Null when an admin named an id get_user() cannot find — a
     * stale or made-up id is never trusted as a real account (1.14.0 review).
     */
    private function offsite_for(array $post): ?int
    {
        $me    = (int) ($this->session['user']['user_id'] ?? 0);
        $named = (int) ($post['offsite_user_id'] ?? 0);

        if (!$this->is_admin || $named <= 0) {
            return $me;
        }

        return $this->userObj->get_user($named) ? $named : null;
    }

    /** $date when it is a real Monday-to-Friday date, else null. Past days pass: the caller decides. */
    private function offsite_day(string $date): ?string
    {
        $parsed = \DateTime::createFromFormat('!Y-m-d', $date);

        return $parsed && $parsed->format('Y-m-d') === $date && (int) $parsed->format('N') <= 5 ? $date : null;
    }

    /** Why this entry cannot be saved, in words, or null. */
    private function offsite_refusal(string $date, string $location, bool $has_desk, $from, $to): ?string
    {
        if ($this->offsite_day($date) === null) {
            return 'That is not a day on the desk grid.';
        }
        if ($date < date('Y-m-d')) {
            return 'That day has passed, so it can no longer be changed.';
        }
        if ($this->db->select("SELECT 1 FROM Deskreservations_holidays WHERE deleted = 0 AND date = :date", ['date' => $date])) {
            return 'The office is closed that day.';
        }
        if ($location === '') {
            return 'Say where you will be, so people know where to find you.';
        }
        if ($has_desk) {
            return OffSite::hours_problem(is_string($from) ? $from : null, is_string($to) ? $to : null);
        }

        return null;
    }

    /** The desk $user_id has booked on $date, as the grid names it ("0101-A"), or null. */
    private function desk_on(int $user_id, string $date): ?string
    {
        foreach ($this->get_reservation(null, $date, $user_id, null) ?: [] as $r) {
            if ((int) ($r['DeskReservations_id'] ?? 0) > 0) {
                return trim(($r['room_number'] ?? '') . '-' . ($r['desk_number'] ?? ''));
            }
        }

        return null;
    }

    /**
     * The panel for one day: who is off-site, and the form for $for's entry.
     * $typed is what a refused save carried, so nothing typed is lost.
     */
    private function offsite_panel_html(string $date, int $for, ?string $error = null, ?array $typed = null): string
    {
        $me       = (int) ($this->session['user']['user_id'] ?? 0);
        $offsite  = new OffSite($this->db);
        $entries  = $offsite->week($date, $date)[$date] ?? [];
        $entry    = $entries[$for] ?? null;
        $editable = $date >= date('Y-m-d');
        $desk     = $editable ? $this->desk_on($for, $date) : null;

        $list = [];
        foreach ($entries as $user_id => $e) {
            $list[] = [
                'name'  => $this->person_name($user_id),
                'where' => $e['location'],
                'hours' => $e['desk_from'] && $e['desk_to'] ? OffSite::hours_long($e['desk_from'], $e['desk_to']) : '',
                'you'   => $user_id === $me,
            ];
        }
        usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return Templater::fill_template($this->module_path . '/assets/templates/offsite-panel.twig', null, [
            'date'      => $date,
            'long'      => date('l, F j', strtotime($date)),
            'list'      => $list,
            'editable'  => $editable,
            'is_me'     => $for === $me,
            'for_name'  => $this->person_name($for),
            'for_id'    => $for,
            //built by User, already escaped
            'picker'    => $this->is_admin && $editable
                ? $this->userObj->user_drop($for, 'Person', 'offsite_user_id', null, select_id: 'es_dr_off_person')
                : '',
            'has_entry' => $entry !== null,
            'location'  => $typed['location'] ?? ($entry['location'] ?? ''),
            'recent'    => $offsite->recent_places($for),
            'desk'      => $desk,
            'desk_from' => OffSite::time_value($typed['desk_from'] ?? null) ?? ($entry['desk_from'] ?? OffSite::DEFAULT_FROM),
            'desk_to'   => OffSite::time_value($typed['desk_to'] ?? null) ?? ($entry['desk_to'] ?? OffSite::DEFAULT_TO),
            'error'     => $error,
            'max'       => OffSite::MAX_LOCATION,
        ]);
    }

    /**
     * The dashboard widget: the signed-in person's next bookings, and the
     * guests they booked, linked to the booking page.
     */
    public function widget($get=[], $post=[]) {

        if (!($this->is_admin || $this->is_user)) {
            return '';
        }

        $me   = (int) ($this->session['user']['user_id'] ?? 0);
        $list = $this->upcoming_bookings(['type' => 'internal', 'id' => $me], true, 6);

        //Off-Site days (1.14.0) beside desk days, soonest first; a desk and an
        //off-site entry on one day both show, desk first.
        $rows = array_map(fn ($r) => $r + ['kind' => 'desk'], $list['rows']);
        $away = (new OffSite($this->db))->upcoming($me, date('Y-m-d'), 7);
        foreach ($away as $o) {
            $rows[] = [
                'kind'  => 'offsite',
                'date'  => $o['date'],
                'short' => date('D M j', strtotime($o['date'])),
                'long'  => date('l, F j', strtotime($o['date'])),
                'today' => $o['date'] === date('Y-m-d'),
                'place' => $o['location'],
            ];
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['kind'] === 'offsite'] <=> [$b['date'], $b['kind'] === 'offsite']);

        return Templater::fill_template($this->module_path . '/assets/templates/widget.twig', null, [
            'rows' => array_slice($rows, 0, 6),
            //count($away) > 6 was redundant: $rows already includes every
            //$away row, so count($rows) > 6 covers it (1.14.0 review).
            'more' => $list['more'] || count($rows) > 6,
            'url'  => $this->internal_links['index'] ?? '',
            'module_folder' => $this->modules_folder . '/' . $this->module_name,
        ]);
    }

    /* =========================================================================
     * USER GUIDE
     * =========================================================================
     * The guide ships as partials under assets/templates/guide-*.twig so the
     * same words serve every audience: everyone gets the everyday section, an
     * admin gets the desks part as well. It is assembled here rather than with
     * {% include %}, which this framework's single-template ArrayLoader cannot
     * resolve.
     *
     * Consumed by estuaries\WelcomeEmail through the 'welcome' block in
     * config.php, which passes the recipient's module role names because that
     * block sets 'guide_takes_roles'.
     * ---------------------------------------------------------------------- */

    /** Guide sections in reading order, and the roles that receive each. */
    const GUIDE_SECTIONS = [
        'paths' => [],
        'user'  => [],
        'admin' => ['[Desk Reservations] Admin'],
    ];

    /**
     * Render the guide for the person receiving it.
     *
     * @param array $role_names this module's roles held by the recipient, as
     *                          named in user_roles. Empty renders the whole
     *                          document, which is what you want when previewing
     *                          it rather than mailing it.
     */
    public function guide_html(array $role_names = []): string
    {

        $parts = [];

        foreach (self::GUIDE_SECTIONS as $section => $roles_for_section) {
            if (empty($roles_for_section)
                || empty($role_names)
                || array_intersect($roles_for_section, $role_names)
            ) {
                $parts[] = $section;
            }
        }

        //Links in email cannot be relative. base_url carries the module marker
        //(…/desk-reservations/m~), which the admin screens hang off; page_url
        //is the booking page as people know it, without the marker.
        $marker = $this->core->reserved_url_words['module_marker'] ?? 'm~';
        $vars = [
            'base_url' => $this->absolute_url(),
            'page_url' => preg_replace('#/' . preg_quote($marker, '#') . '/?$#', '', $this->absolute_url()),
        ];
        $html = '';

        foreach ($parts as $part) {
            if (!preg_match('/^[a-z]+$/', (string) $part)) {
                continue;
            }

            $file = $this->module_path . '/assets/templates/guide-' . $part . '.twig';

            if (is_file($file)) {
                $html .= Templater::fill_template($file, null, $vars);
            }
        }

        return $html;
    }

    /**
     * An ABSOLUTE url for one of this module's routes.
     *
     * url_up_to_module is site-RELATIVE. Fine for a link on the page, wrong for
     * anything that leaves it: in an email a relative href resolves against the
     * mail client's own document rather than the site.
     *
     * Pass the route path with its leading slash.
     */
    private function absolute_url(string $route_path = ''): string
    {

        return $this->core->full_base_web_url
             . $this->url_up_to_module
             . $route_path;
    }

}