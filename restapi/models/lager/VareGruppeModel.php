<?php
include_once __DIR__ . "/../finans/AccountModel.php";

class VareGruppeModel
{
    // Properties to match database columns
    private $id;
    private $description;
    private $codeNo;
    private $fiscalYear;

    # Boolean options
    private $reversePayment;
    private $taxFree;
    private $inventory;
    private $batch;
    private $operation;

    # Konti
    private $buyAccount;
    private $sellAccount;
    private $buyEuAccount;
    private $sellEuAccount;
    private $buyOutsideEuAccount;
    private $sellOutsideEuAccount;

    // 20261224 CL/MMR SST-1229 A PUT emptied every account slot whose stored account is not in the chart of accounts, also slots it did not send.
    //                 save() wrote every column from what was loaded, and the AccountModel for an unknown number has no kontonr.
    //                 An update now writes only the columns a setter was given, and a sent account that is not in the group's fiscal year is refused.
    //                 The other values save() and loadFromKodenr() put in SQL are escaped or cast.
    // Account property => grupper column
    private static $accountColumns = array(
        'buyAccount' => 'box3', 'sellAccount' => 'box4', 'buyEuAccount' => 'box11',
        'sellEuAccount' => 'box12', 'buyOutsideEuAccount' => 'box13', 'sellOutsideEuAccount' => 'box14',
    );
    // Other property => grupper column
    private static $plainColumns = array(
        'description' => 'beskrivelse', 'codeNo' => 'kodenr', 'fiscalYear' => 'fiscal_year',
        'reversePayment' => 'box6', 'taxFree' => 'box7', 'inventory' => 'box8', 'batch' => 'box9', 'operation' => 'box10',
    );
    // Property => true for each plain property a setter was given
    private $sentFields = array();
    // Account property => the value a setter was given
    private $sentAccounts = array();
    // 20261224 CL/MMR SST-1229 GET showed an account the chart of accounts does not hold as an object of nulls, so the stored number was not shown.
    //                 The accounts were also looked up in the global fiscal year, even for a group of another year.
    //                 The account objects are now loaded in the group's own fiscal year, and an account that year does not hold shows its stored number.
    //                 An update validates the sent accounts in the fiscal year of the locked row, and a save answers with the row as stored.
    // Account property => the account number stored in its column, for each filled slot
    private $accountNumbers = array();

    /**
     * Constructor - can create an empty Vare or load an existing one by ID
     * 
     * @param int|null $id Optional ID to load existing item
     */
    public function __construct($id = null, $kodenr = null)
    {
        if ($id !== null) {
            $this->loadFromId($id);
        }
        if ($kodenr !== null) {
            $this->loadFromKodenr($kodenr);
        }
    }

    /**
     * Load item details from database by ID
     * 
     * @param int $id
     * @return bool Success status
     */
    private function loadFromId($id)
    {
        global $regnaar;

        // 20261008 CL/LH: id comes straight from ?id= - cast it, and only match product groups
        // (any grupper row - fiscal years, warehouses, VAT codes - used to load as a product group).
        $qtxt = "SELECT * FROM grupper WHERE id = " . (int)$id . " AND art = 'VG'";
        $q = db_select($qtxt, __FILE__ . " linje " . __LINE__);

        if ($r = db_fetch_array($q)) {
            $this->id = (int)$r['id'];
            $this->description = $r['beskrivelse'];
            $this->codeNo = (int)$r['kodenr'];
            $this->fiscalYear = (int)$r['fiscal_year'];

            $this->reversePayment = $r['box6'];
            $this->taxFree = $r['box7'];
            $this->inventory = $r['box8'];
            $this->batch = $r['box9'];
            $this->operation = $r['box10'];

            // 20261105 CL/LH buyOutsideEuAccount is box13 (Alt. varekøbskonto uden for EU), the slot save() writes.
            //                Both loaders read box2 (Lagertræk), so GET showed that account and a PUT without the field copied it into box13.
            $this->loadAccounts($r);

            return true;
        }

        return false;
    }

    /**
     * Load item details from database by kodenr
     * 
     * @param int $kodenr
     * @return bool Success status
     */
    private function loadFromKodenr($kodenr)
    {
        global $regnaar;

        $qtxt = "SELECT * FROM grupper WHERE fiscal_year = " . (int)$regnaar . " AND art='VG' AND kodenr = '" . db_escape_string($kodenr) . "'";
        $q = db_select($qtxt, __FILE__ . " linje " . __LINE__);

        if ($r = db_fetch_array($q)) {
            $this->id = (int)$r['id'];
            $this->description = $r['beskrivelse'];
            $this->codeNo = (int)$r['kodenr'];
            $this->fiscalYear = (int)$r['fiscal_year'];

            $this->reversePayment = $r['box6'];
            $this->taxFree = $r['box7'];
            $this->inventory = $r['box8'];
            $this->batch = $r['box9'];
            $this->operation = $r['box10'];

            $this->loadAccounts($r);

            return true;
        }

        return false;
    }


    /**
     * Save/update the current item
     *
     * An update writes only the columns a setter was given. After a successful write the model is loaded again from
     * the stored row, so toArray() shows what was saved.
     *
     * @return bool|string true when saved, false when the write failed, or why the values were refused (nothing written)
     */
    public function save()
    {
        global $regnaar;

        if ($this->id && isset($this->sentFields['fiscalYear'])) {
            $fiscalYear = is_int($this->fiscalYear) || is_string($this->fiscalYear) ? (string)$this->fiscalYear : '';
            // fiscal_year is an integer column (largest 2147483647)
            if (!preg_match('/\A[0-9]{1,10}\z/', $fiscalYear) || (int)$fiscalYear > 2147483647) {
                return "fiscalYear must be a whole number from 0 to 2147483647";
            }
            $this->fiscalYear = (int)$this->fiscalYear;
        }

        if ($this->id) {
            // Update existing item: only the columns a setter was given, checked against the row as it is when locked,
            // so a fiscal year another connection changed after the load is the one a sent account must exist in.
            transaktion('begin');
            try {
                $qtxt = "SELECT fiscal_year FROM grupper WHERE id = " . (int)$this->id . " AND art = 'VG' FOR UPDATE";
                $locked = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
                if (!$locked) {
                    transaktion('rollback');
                    return false;
                }
                $year = isset($this->sentFields['fiscalYear']) ? (int)$this->fiscalYear : (int)$locked['fiscal_year'];
                $accounts = $this->accountColumnsForSave($year ? $year : (int)$regnaar);
                if (is_string($accounts)) {
                    transaktion('rollback');
                    return $accounts;
                }
                $set = array();
                foreach (self::$plainColumns as $property => $column) {
                    if (isset($this->sentFields[$property])) {
                        $set[] = $column . ' = ' . $this->plainValueSql($property);
                    }
                }
                foreach ($accounts as $column => $value) {
                    $set[] = "$column = '" . db_escape_string($value) . "'";
                }
                if ($set) {
                    $qtxt = "UPDATE grupper SET " . implode(', ', $set) . " WHERE id = " . (int)$this->id;
                    $q = db_modify($qtxt, __FILE__ . " linje " . __LINE__);
                    if (explode("\t", $q)[0] != "0") {
                        transaktion('rollback');
                        return false;
                    }
                }
                // Read the row back while it is still locked, so the response is the version this save wrote
                if (!$this->reloadAfterSave()) {
                    transaktion('rollback');
                    return false;
                }
                transaktion('commit');
            } catch (Throwable $e) {
                transaktion('rollback');
                throw $e;
            }
            return true;
        } else {
            // Insert new item
            $accounts = $this->accountColumnsForSave((int)$regnaar);
            if (is_string($accounts)) {
                return $accounts;
            }
            $accounts += array_fill_keys(array_values(self::$accountColumns), '');
            $description = db_escape_string((string)$this->description);
            $code_no = db_escape_string((string)$this->codeNo);
            $reverse_payment = db_escape_string((string)$this->reversePayment);
            $tax_free = db_escape_string((string)$this->taxFree);
            $inventory = db_escape_string((string)$this->inventory);
            $batch = db_escape_string((string)$this->batch);
            $operation = db_escape_string((string)$this->operation);
            $buy_account_val = db_escape_string($accounts['box3']);
            $sell_account_val = db_escape_string($accounts['box4']);
            $buy_eu_account_val = db_escape_string($accounts['box11']);
            $sell_eu_account_val = db_escape_string($accounts['box12']);
            $buy_outside_eu_account_val = db_escape_string($accounts['box13']);
            $sell_outside_eu_account_val = db_escape_string($accounts['box14']);
            $fiscal_year = (int)$regnaar;

            $qtxt = "INSERT INTO grupper (
                art, 
                beskrivelse, 
                kodenr, 
                fiscal_year, 
                box6, 
                box7, 
                box8, 
                box9, 
                box10, 
                box3, 
                box4, 
                box11, 
                box12, 
                box13, 
                box14
            ) VALUES (
                'VG',
                '$description',
                '$code_no',
                '$fiscal_year',
                '$reverse_payment',
                '$tax_free',
                '$inventory',
                '$batch',
                '$operation',
                '$buy_account_val', 
                '$sell_account_val', 
                '$buy_eu_account_val', 
                '$sell_eu_account_val', 
                '$buy_outside_eu_account_val', 
                '$sell_outside_eu_account_val'
            )";
            // In one transaction, so the row read back for the response is the one this insert wrote
            transaktion('begin');
            try {
                $q = db_modify($qtxt, __FILE__ . " linje " . __LINE__);
                if (explode("\t", $q)[0] != "0") {
                    transaktion('rollback');
                    return false;
                }
                // SELECT the id from grupper i just inserted row
                /* this dosent exists $this->id = db_insert_id(); the function db_insert_id() dose not exists */
                $idQuery = db_select("SELECT currval('grupper_id_seq') as id", __FILE__ . " linje " . __LINE__);
                if ($r = db_fetch_array($idQuery)) {
                    $this->id = (int)$r['id'];
                }
                if (!$this->id || !$this->reloadAfterSave()) {
                    transaktion('rollback');
                    $this->id = NULL;
                    return false;
                }
                transaktion('commit');
            } catch (Throwable $e) {
                transaktion('rollback');
                $this->id = NULL;
                throw $e;
            }
            return true;
        }
    }

    /**
     * After a write, inside its transaction: load the row as stored, so the response shows what was saved (its fiscal
     * year and all six accounts, also a column another connection changed), and forget what the setters were given
     *
     * @return bool false when the row is not there (the caller rolls back)
     */
    private function reloadAfterSave()
    {
        if (!$this->loadFromId($this->id)) {
            return false;
        }
        $this->sentFields = array();
        $this->sentAccounts = array();
        return true;
    }

    /**
     * Fill the six account properties from a grupper VG row, looked up in the group's own fiscal year
     *
     * @param array $r The grupper row (box3, box4, box11-box14 and fiscal_year)
     * @return void
     */
    private function loadAccounts($r)
    {
        global $regnaar;

        $year = (int)$r['fiscal_year'] ? (int)$r['fiscal_year'] : (int)$regnaar;
        $this->accountNumbers = array();
        foreach (self::$accountColumns as $property => $column) {
            $number = (string)$r[$column];
            if ($number === '') {
                $this->$property = NULL;
                continue;
            }
            $this->accountNumbers[$property] = $number;
            $this->$property = self::accountInYear($number, $year);
        }
    }

    /**
     * The account with this number in the chart of accounts of a fiscal year
     *
     * @param string $number Account number as a grupper box stores it
     * @param int $year Fiscal year (kodenr of a grupper RA row)
     * @return AccountModel|null null when the year has no such account
     */
    private static function accountInYear($number, $year)
    {
        global $regnaar;

        // AccountModel puts the number unquoted in SQL, so only a number the year holds (found with an escaped query) reaches it
        if (!preg_match('/\A[0-9]{1,15}\z/', $number)) {
            return NULL;
        }
        $qtxt = "SELECT id FROM kontoplan WHERE kontonr = '" . db_escape_string($number) . "' AND regnskabsaar = " . (int)$year;
        if (!db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__))) {
            return NULL;
        }
        // AccountModel looks the number up in the global fiscal year
        $globalYear = $regnaar;
        $regnaar = (int)$year;
        try {
            $account = new AccountModel(NULL, $number);
        } finally {
            $regnaar = $globalYear;
        }
        return $account->getId() !== NULL ? $account : NULL;
    }

    /**
     * An account slot as GET answers it
     *
     * @param string $property Key of self::$accountColumns
     * @return array{id: int|null, kontonr: int|string|null, beskrivelse: string|null, kontotype: string|null, moms: string|null,
     *               fra_kto: int|null, til_kto: int|null, lukket: string|null, primo: float|null, saldo: float|null,
     *               genvej: string|null, overfor_til: string|null, anvendelse: string|null, modkonto: string|null,
     *               valuta: string|null, valutakurs: string|null, map_to: string|null}|null
     *         The account (AccountModel::toArray()); for a stored number the group's fiscal year does not hold the same
     *         keys with kontonr = that number (int when digits only, else the stored text) and every other value null;
     *         null for an empty slot
     */
    private function accountArray($property)
    {
        if ($this->$property instanceof AccountModel) {
            return $this->$property->toArray();
        }
        if (!isset($this->accountNumbers[$property])) {
            return NULL;
        }
        $number = $this->accountNumbers[$property];
        $account = array_fill_keys(array_keys((new AccountModel())->toArray()), NULL);
        $account['kontonr'] = preg_match('/\A[0-9]{1,15}\z/', $number) ? (int)$number : $number;
        return $account;
    }

    /**
     * A plain property as an SQL value for its grupper column
     *
     * @param string $property Key of self::$plainColumns
     * @return string fiscal_year cast to a whole number, every other value escaped and quoted
     */
    private function plainValueSql($property)
    {
        if ($property === 'fiscalYear') {
            return (string)(int)$this->fiscalYear;
        }
        return "'" . db_escape_string((string)$this->$property) . "'";
    }

    /**
     * The account columns save() writes: those a setter was given
     *
     * null or '' empties the slot. Any other value must be the number of an account in the chart of accounts of
     * $year, as the product group settings page requires. A slot no setter was given is left out, so an update keeps
     * what is stored and an insert stores ''.
     *
     * @param int $year Fiscal year (kodenr of a grupper RA row) a sent account must exist in
     * @return array<string, string>|string grupper column => value, or the refusal of a sent account
     */
    private function accountColumnsForSave($year)
    {
        $columns = array();
        foreach (self::$accountColumns as $property => $column) {
            if (!array_key_exists($property, $this->sentAccounts)) {
                continue;
            }
            $sent = $this->sentAccounts[$property];
            if ($sent === null || $sent === '') {
                $columns[$column] = '';
                continue;
            }
            if ($sent instanceof AccountModel) {
                $sent = $sent->getKontonr();
            }
            $number = (is_int($sent) || is_float($sent) || is_string($sent)) ? (string)$sent : '';
            if (!preg_match('/\A[0-9]+\z/', $number)) {
                return "$property must be an account number";
            }
            $qtxt = "SELECT kontonr FROM kontoplan WHERE kontonr = '" . db_escape_string($number) . "' AND regnskabsaar = " . (int)$year;
            $r = db_fetch_array(db_select($qtxt, __FILE__ . " linje " . __LINE__));
            if (!$r) {
                return "$property: account $number does not exist in the chart of accounts";
            }
            $columns[$column] = (string)$r['kontonr'];
        }
        return $columns;
    }

    /**
     * Delete the current item
     * 
     * @return bool Success status
     */
    public function delete()
    {
        if (!$this->id) {
            return false;
        }

        $qtxt = "DELETE FROM grupper WHERE id = $this->id";
        $q = db_modify($qtxt, __FILE__ . " linje " . __LINE__);

        return explode("\t", $q)[0] == "0";
    }

    // 20261008 CL/LH: swagger documents codeNo / description / fiscalYear for orderBy/field,
    // but only the Danish column names were accepted. Both are accepted now.
    private static $apiFieldColumns = [
        'codeNo' => 'kodenr', 'description' => 'beskrivelse', 'fiscalYear' => 'fiscal_year',
    ];

    private static function apiFieldToColumn($field)
    {
        return self::$apiFieldColumns[$field] ?? $field;
    }

    /**
     * Class method to get all VareGruppe items
     *
     * @param string $orderBy Column to order by (default: kodenr)
     * @param string $orderDirection Sort direction (default: ASC)
     * @return VareGruppeModel[] Array of VareGruppe objects
     */
    public static function getAllItems($orderBy = 'kodenr', $orderDirection = 'ASC')
    {
        global $regnaar;

        $orderBy = self::apiFieldToColumn($orderBy);
        // Whitelist allowed order by columns to prevent SQL injection
        $allowedOrderBy = ['id', 'kodenr', 'beskrivelse', 'fiscal_year'];
        $orderBy = in_array($orderBy, $allowedOrderBy) ? $orderBy : 'kodenr';

        // Validate order direction
        $orderDirection = strtoupper($orderDirection) === 'DESC' ? 'DESC' : 'ASC';

        $qtxt = "SELECT id FROM grupper WHERE art = 'VG' AND fiscal_year = '$regnaar' ORDER BY $orderBy $orderDirection";
        $q = db_select($qtxt, __FILE__ . " linje " . __LINE__);

        $items = [];
        while ($r = db_fetch_array($q)) {
            $items[] = new VareGruppeModel($r['id']);
        }
        return $items;
    }

    /**
     * Class method to find VareGruppe items by a specific field
     *
     * @param string $field Field to search
     * @param string $value Value to match
     * @return VareGruppeModel[] Array of matching VareGruppe objects
     */
    public static function findBy($field, $value)
    {
        global $regnaar;

        $field = self::apiFieldToColumn($field);
        // Whitelist allowed search fields
        $allowedFields = ['id', 'kodenr', 'beskrivelse', 'fiscal_year'];
        if (!in_array($field, $allowedFields)) {
            return [];
        }

        $qtxt = "SELECT id FROM grupper WHERE art = 'VG' AND fiscal_year = '$regnaar' AND $field = '" . db_escape_string($value) . "'";
        $q = db_select($qtxt, __FILE__ . " linje " . __LINE__);

        $items = [];
        while ($r = db_fetch_array($q)) {
            $items[] = new VareGruppeModel($r['id']);
        }
        return $items;
    }

    /**
     * Method to convert object to array
     *
     * @return array Associative array of item properties
     */
    public function toArray()
    {
        return array(
            'id' => $this->id,
            'codeNo' => $this->codeNo,
            'description' => $this->description,
            'fiscalYear' => $this->fiscalYear,
            'reversePayment' => $this->reversePayment == "on",
            'taxFree' => $this->taxFree == "on",
            'inventory' => $this->inventory == "on",
            'batch' => $this->batch == "on",
            'operation' => $this->operation == "on",
            'accounts' => array(
                'buyAccount' => $this->accountArray('buyAccount'),
                'sellAccount' => $this->accountArray('sellAccount'),
                'buyEuAccount' => $this->accountArray('buyEuAccount'),
                'sellEuAccount' => $this->accountArray('sellEuAccount'),
                'buyOutsideEuAccount' => $this->accountArray('buyOutsideEuAccount'),
                'sellOutsideEuAccount' => $this->accountArray('sellOutsideEuAccount')
            )
        );
    }

    // Getter methods
    public function getId()
    {
        return $this->id;
    }
    public function getCodeNo()
    {
        return $this->codeNo;
    }
    public function getFiscalYear()
    {
        return $this->fiscalYear;
    }
    public function getDescription()
    {
        return $this->description;
    }
    public function getReversePayment()
    {
        return $this->reversePayment;
    }
    public function getTaxFree()
    {
        return $this->taxFree;
    }
    public function getInventory()
    {
        return $this->inventory;
    }
    public function getBatch()
    {
        return $this->batch;
    }
    public function getOperation()
    {
        return $this->operation;
    }
    public function getBuyAccount()
    {
        return $this->buyAccount;
    }
    public function getSellAccount()
    {
        return $this->sellAccount;
    }
    public function getBuyEuAccount()
    {
        return $this->buyEuAccount;
    }
    public function getSellEuAccount()
    {
        return $this->sellEuAccount;
    }
    public function getBuyOutsideEuAccount()
    {
        return $this->buyOutsideEuAccount;
    }
    public function getSellOutsideEuAccount()
    {
        return $this->sellOutsideEuAccount;
    }

    /**
     * The API's boolean options as SALDI stores them: 'on' when ticked, '' when not.
     *
     * @param mixed $value JSON true/false; "on", "1", 1 and "true" also count as ticked
     * @return string 'on' or ''
     */
    private static function checkboxValue($value)
    {
        // 20261105 CL/LH A JSON true was stored as '1', which SALDI and toArray() read as not ticked.
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'on' : '';
    }

    // Setter methods
    public function setCodeNo($codeNo)
    {
        $this->sentFields['codeNo'] = true;
        $this->codeNo = $codeNo;
    }
    public function setFiscalYear($fiscalYear)
    {
        $this->sentFields['fiscalYear'] = true;
        $this->fiscalYear = $fiscalYear;
    }
    public function setDescription($description)
    {
        $this->sentFields['description'] = true;
        $this->description = $description;
    }
    public function setReversePayment($reversePayment)
    {
        $this->sentFields['reversePayment'] = true;
        $this->reversePayment = self::checkboxValue($reversePayment);
    }
    public function setTaxFree($taxFree)
    {
        $this->sentFields['taxFree'] = true;
        $this->taxFree = self::checkboxValue($taxFree);
    }
    public function setInventory($inventory)
    {
        $this->sentFields['inventory'] = true;
        $this->inventory = self::checkboxValue($inventory);
    }
    public function setBatch($batch)
    {
        $this->sentFields['batch'] = true;
        $this->batch = self::checkboxValue($batch);
    }
    public function setOperation($operation)
    {
        $this->sentFields['operation'] = true;
        $this->operation = self::checkboxValue($operation);
    }
    public function setBuyAccount($buyAccount)
    {
        $this->sentAccounts['buyAccount'] = $buyAccount;
        if (is_numeric($buyAccount) && $buyAccount != "") {
            $this->buyAccount = new AccountModel($id = NULL, $kontonr = $buyAccount);
        } elseif (is_object($buyAccount)) {
            $this->buyAccount = $buyAccount;
        } else {
            $this->buyAccount = NULL;
        }
    }
    public function setSellAccount($sellAccount)
    {
        $this->sentAccounts['sellAccount'] = $sellAccount;
        if (is_numeric($sellAccount) && $sellAccount != "") {
            $this->sellAccount = new AccountModel($id = NULL, $kontonr = $sellAccount);
        } elseif (is_object($sellAccount)) {
            $this->sellAccount = $sellAccount;
        } else {
            $this->sellAccount = NULL;
        }
    }
    public function setBuyEuAccount($buyEuAccount)
    {
        $this->sentAccounts['buyEuAccount'] = $buyEuAccount;
        if (is_numeric($buyEuAccount) && $buyEuAccount != "") {
            $this->buyEuAccount = new AccountModel($id = NULL, $kontonr = $buyEuAccount);
        } elseif (is_object($buyEuAccount)) {
            $this->buyEuAccount = $buyEuAccount;
        } else {
            $this->buyEuAccount = NULL;
        }
    }
    public function setSellEuAccount($sellEuAccount)
    {
        $this->sentAccounts['sellEuAccount'] = $sellEuAccount;
        if (is_numeric($sellEuAccount) && $sellEuAccount != "") {
            $this->sellEuAccount = new AccountModel($id = NULL, $kontonr = $sellEuAccount);
        } elseif (is_object($sellEuAccount)) {
            $this->sellEuAccount = $sellEuAccount;
        } else {
            $this->sellEuAccount = NULL;
        }
    }
    public function setBuyOutsideEuAccount($buyOutsideEuAccount)
    {
        $this->sentAccounts['buyOutsideEuAccount'] = $buyOutsideEuAccount;
        if (is_numeric($buyOutsideEuAccount) && $buyOutsideEuAccount != "") {
            $this->buyOutsideEuAccount = new AccountModel($id = NULL, $kontonr = $buyOutsideEuAccount);
        } elseif (is_object($buyOutsideEuAccount)) {
            $this->buyOutsideEuAccount = $buyOutsideEuAccount;
        } else {
            $this->buyOutsideEuAccount = NULL;
        }
    }
    public function setSellOutsideEuAccount($sellOutsideEuAccount)
    {
        $this->sentAccounts['sellOutsideEuAccount'] = $sellOutsideEuAccount;
        if (is_numeric($sellOutsideEuAccount) && $sellOutsideEuAccount != "") {
            $this->sellOutsideEuAccount = new AccountModel($id = NULL, $kontonr = $sellOutsideEuAccount);
        } elseif (is_object($sellOutsideEuAccount)) {
            $this->sellOutsideEuAccount = $sellOutsideEuAccount;
        } else {
            $this->sellOutsideEuAccount = NULL;
        }
    }
}