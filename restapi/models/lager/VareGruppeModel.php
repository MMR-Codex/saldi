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

            $this->buyAccount = $r['box3'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box3']) : NULL;
            $this->sellAccount = $r['box4'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box4']) : NULL;
            $this->buyEuAccount = $r['box11'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box11']) : NULL;
            $this->sellEuAccount = $r['box12'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box12']) : NULL;
            // 20261105 CL/LH buyOutsideEuAccount is box13 (Alt. varekøbskonto uden for EU), the slot save() writes.
            //                Both loaders read box2 (Lagertræk), so GET showed that account and a PUT without the field copied it into box13.
            $this->buyOutsideEuAccount = $r['box13'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box13']) : NULL;
            $this->sellOutsideEuAccount = $r['box14'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box14']) : NULL;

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

            $this->buyAccount = $r['box3'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box3']) : NULL;
            $this->sellAccount = $r['box4'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box4']) : NULL;
            $this->buyEuAccount = $r['box11'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box11']) : NULL;
            $this->sellEuAccount = $r['box12'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box12']) : NULL;
            $this->buyOutsideEuAccount = $r['box13'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box13']) : NULL;
            $this->sellOutsideEuAccount = $r['box14'] != "" ? new AccountModel($id = NULL, $kontonr = $r['box14']) : NULL;

            return true;
        }

        return false;
    }


    /**
     * Save/update the current item
     *
     * An update writes only the columns a setter was given.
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
        $year = $this->id && (int)$this->fiscalYear ? (int)$this->fiscalYear : (int)$regnaar;
        $accounts = $this->accountColumnsForSave($year);
        if (is_string($accounts)) {
            return $accounts;
        }

        if ($this->id) {
            // Update existing item: only the columns a setter was given
            $set = array();
            foreach (self::$plainColumns as $property => $column) {
                if (isset($this->sentFields[$property])) {
                    $set[] = $column . ' = ' . $this->plainValueSql($property);
                }
            }
            foreach ($accounts as $column => $value) {
                $set[] = "$column = '" . db_escape_string($value) . "'";
            }
            if (!$set) {
                return true;
            }
            $qtxt = "UPDATE grupper SET " . implode(', ', $set) . " WHERE id = " . (int)$this->id;
            $q = db_modify($qtxt, __FILE__ . " linje " . __LINE__);
            
            return explode("\t", $q)[0] == "0";
        } else {
            // Insert new item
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
            $q = db_modify($qtxt, __FILE__ . " linje " . __LINE__);
            // SELECT the id from grupper i just inserted row
            /* this dosent exists $this->id = db_insert_id(); the function db_insert_id() dose not exists */
            
            $idQuery = db_select("SELECT currval('grupper_id_seq') as id", __FILE__ . " linje " . __LINE__);
            if ($r = db_fetch_array($idQuery)) {
                $this->id = (int)$r['id'];
            }
            // If insert is successful, set the new ID
            return explode("\t", $q)[0] == "0";
        }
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
                'buyAccount' => ($this->buyAccount !== NULL && is_object($this->buyAccount)) ? $this->buyAccount->toArray() : $this->buyAccount,
                'sellAccount' => ($this->sellAccount !== NULL && is_object($this->sellAccount)) ? $this->sellAccount->toArray() : $this->sellAccount,
                'buyEuAccount' => ($this->buyEuAccount !== NULL && is_object($this->buyEuAccount)) ? $this->buyEuAccount->toArray() : $this->buyEuAccount,
                'sellEuAccount' => ($this->sellEuAccount !== NULL && is_object($this->sellEuAccount)) ? $this->sellEuAccount->toArray() : $this->sellEuAccount,
                'buyOutsideEuAccount' => ($this->buyOutsideEuAccount !== NULL && is_object($this->buyOutsideEuAccount)) ? $this->buyOutsideEuAccount->toArray() : $this->buyOutsideEuAccount,
                'sellOutsideEuAccount' => ($this->sellOutsideEuAccount !== NULL && is_object($this->sellOutsideEuAccount)) ? $this->sellOutsideEuAccount->toArray() : $this->sellOutsideEuAccount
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