<?php

namespace Keel\App\Controllers;

use Keel\App\Models\OvernightStop;
use Keel\App\Services\Overnight\OvernightImporter;
use Keel\App\Services\Overnight\OvernightStopValidator;
use Keel\App\Services\Overnight\PlaceLink;
use Keel\Core\Activity;
use Keel\Core\Controller;
use Keel\Core\ErrorHandler;
use Keel\Core\Request;

/**
 * /admin/overnight: the curated list of places to stop for the night (super admins only; the
 * route group sends anyone else to the dashboard). Add, edit, verify, retire and restore stops,
 * and import them from a CSV. Every stop says where its information came from (source); only
 * sources Waypoint may use belong here (docs/overnight.md).
 */
class OvernightAdminController extends Controller
{
    /** ?status= is looked up here, never echoed, so a link cannot put words on the page. */
    private const STATUS_MESSAGES = [
        'created' => 'Stop added.',
        'updated' => 'Stop updated.',
        'verified' => 'Marked as checked today. Reports from before now no longer count toward a change.',
        'retired' => 'Stop retired. It no longer shows in searches or Look Ahead.',
        'restored' => 'Stop restored.',
    ];

    private const PER_PAGE = 50;

    /** GET /admin/overnight?q=&status=&page= */
    public function index(Request $request): void
    {
        $query = trim((string) $request->input('q', ''));
        $filter = (string) $request->input('status', '');
        $filter = in_array($filter, [...OvernightStop::STATUSES, 'retired'], true) ? $filter : '';
        $page = max(1, (int) $request->input('page', 1));
        $found = OvernightStop::search(mb_substr($query, 0, 100), $filter === '' ? null : $filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        $this->view('admin.overnight.index', [
            'title' => 'Overnight stops · Waypoint',
            'stops' => $found['rows'],
            'total' => $found['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($found['total'] / self::PER_PAGE)),
            'query' => $query,
            'filter' => $filter,
            'counts' => OvernightStop::countsByBrandAndStatus(),
            'pending' => array_combine(array_column($found['rows'], 'id'), array_map(OvernightStop::pendingReports(...), $found['rows'])) ?: [],
            'status' => self::STATUS_MESSAGES[(string) $request->input('status_message', '')] ?? null,
        ]);
    }

    /** GET /admin/overnight/create */
    public function create(Request $request): void
    {
        $this->renderForm(null, ['rv_hookups' => OvernightStop::UNKNOWN, 'reservable' => OvernightStop::UNKNOWN, 'hookup_types' => []], []);
    }

    /** POST /admin/overnight */
    public function store(Request $request): void
    {
        [$values, $errors, $input] = $this->validated($request);

        if ($errors !== []) {
            http_response_code(422);
            $this->renderForm(null, $input, $errors);
            return;
        }

        $id = OvernightStop::create($values + (new PlaceLink())->find($values), true);
        Activity::log('overnight.created', 'OvernightStop', $id, []);
        $this->redirect('/admin/overnight?status_message=created');
    }

    /** GET /admin/overnight/{id}/edit */
    public function edit(Request $request, string $id): void
    {
        $stop = $this->stopOr404($id);
        $this->renderForm($stop, [
            'name' => $stop['name'],
            'brand' => $stop['brand'],
            'lat' => (string) $stop['lat'],
            'lng' => (string) $stop['lng'],
            'rv_hookups' => $stop['rv_hookups'],
            'hookup_types' => $stop['hookup_types'],
            'sites' => $stop['sites'] === null ? '' : (string) $stop['sites'],
            'reservable' => $stop['reservable'],
            'reservation_url' => $stop['reservation_url'],
            'source' => $stop['source'],
            'notes' => $stop['notes'],
        ], []);
    }

    /** POST /admin/overnight/{id}/update */
    public function update(Request $request, string $id): void
    {
        $stop = $this->stopOr404($id);
        [$values, $errors, $input] = $this->validated($request);

        if ($errors !== []) {
            http_response_code(422);
            $this->renderForm($stop, $input, $errors);
            return;
        }

        // Moved, or not linked yet: look for its OpenStreetMap place again.
        if ($stop['place_id'] === null || abs($stop['lat'] - $values['lat']) > 1e-6 || abs($stop['lng'] - $values['lng']) > 1e-6) {
            $values += (new PlaceLink())->find($values, $stop['id']) + ['place_id' => null, 'osm_ref' => null];
        }

        OvernightStop::update($stop['id'], $values);
        Activity::log('overnight.updated', 'OvernightStop', $stop['id'], []);
        $this->redirect('/admin/overnight?status_message=updated');
    }

    /** POST /admin/overnight/{id}/verify: checked today, as it stands. */
    public function verify(Request $request, string $id): void
    {
        $stop = $this->stopOr404($id);
        OvernightStop::verify($stop['id']);
        Activity::log('overnight.verified', 'OvernightStop', $stop['id'], []);
        $this->redirect('/admin/overnight?status_message=verified');
    }

    /** POST /admin/overnight/{id}/retire */
    public function retire(Request $request, string $id): void
    {
        $stop = $this->stopOr404($id);
        OvernightStop::retire($stop['id']);
        Activity::log('overnight.retired', 'OvernightStop', $stop['id'], []);
        $this->redirect('/admin/overnight?status_message=retired');
    }

    /** POST /admin/overnight/{id}/restore */
    public function restore(Request $request, string $id): void
    {
        $stop = $this->stopOr404($id);
        OvernightStop::restore($stop['id']);
        Activity::log('overnight.restored', 'OvernightStop', $stop['id'], []);
        $this->redirect('/admin/overnight?status_message=restored');
    }

    /** GET /admin/overnight/import */
    public function importForm(Request $request): void
    {
        $this->view('admin.overnight.import', ['title' => 'Import overnight stops · Waypoint', 'report' => null, 'csv' => '']);
    }

    /**
     * POST /admin/overnight/import: a CSV file (csv_file), or CSV pasted into csv_text. Answers
     * with what was added, updated and left as it was, and each bad row with what to fix.
     */
    public function import(Request $request): void
    {
        $upload = $_FILES['csv_file'] ?? null;
        $csv = (string) $request->input('csv_text', '');

        if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file((string) $upload['tmp_name'])) {
            $csv = (string) file_get_contents((string) $upload['tmp_name'], false, null, 0, OvernightImporter::MAX_BYTES + 1);
        } elseif (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            http_response_code(422);
            $this->view('admin.overnight.import', ['title' => 'Import overnight stops · Waypoint', 'report' => ['problem' => 'The file didn\'t upload. Try again, or paste the CSV instead.'], 'csv' => '']);
            return;
        }

        if (trim($csv) === '') {
            http_response_code(422);
            $this->view('admin.overnight.import', ['title' => 'Import overnight stops · Waypoint', 'report' => ['problem' => 'Choose a CSV file or paste the CSV.'], 'csv' => '']);
            return;
        }

        $report = (new OvernightImporter())->import($csv);

        if ($report['problem'] === null) {
            Activity::log('overnight.imported', 'OvernightStop', null, [
                'created' => $report['created'],
                'updated' => $report['updated'],
                'rejected' => count($report['rejected']),
            ]);
        } else {
            http_response_code(422);
        }

        // Pasted text comes back for fixing; a file isn't echoed.
        $this->view('admin.overnight.import', ['title' => 'Import overnight stops · Waypoint', 'report' => $report, 'csv' => $report['rejected'] !== [] || $report['problem'] !== null ? (string) $request->input('csv_text', '') : '']);
    }

    /** @return array{0: array, 1: array<string, string>, 2: array} values, errors, what was typed */
    private function validated(Request $request): array
    {
        $input = [];

        foreach (['name', 'brand', 'lat', 'lng', 'rv_hookups', 'sites', 'reservable', 'reservation_url', 'source', 'notes'] as $key) {
            $input[$key] = (string) $request->input($key, '');
        }

        $types = $request->input('hookup_types', []);
        $input['hookup_types'] = is_array($types) ? array_values(array_map('strval', $types)) : [];
        [$values, $errors] = OvernightStopValidator::validate($input);

        return [$values, $errors, $input];
    }

    private function renderForm(?array $stop, array $values, array $errors): void
    {
        $this->view('admin.overnight.form', [
            'title' => ($stop === null ? 'Add a stop' : 'Edit stop') . ' · Waypoint',
            'stop' => $stop,
            'values' => $values,
            'errors' => $errors,
            'pending' => $stop === null ? null : OvernightStop::pendingReports($stop),
        ]);
    }

    private function stopOr404(string $id): array
    {
        $stop = ctype_digit($id) ? OvernightStop::find((int) $id) : null;

        if ($stop === null) {
            ErrorHandler::render(404);
        }

        return $stop;
    }
}
