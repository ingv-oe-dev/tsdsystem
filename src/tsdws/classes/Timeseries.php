<?php
require_once("QueryManager.php");

// Timeseries class
Class Timeseries extends QueryManager {
	
	private $TIME_COLUMN_NAME = "time";
	private $tablename = "tsd_main.timeseries";
	private $mapping_table = "tsd_main.timeseries_mapping_channels";
	
	public function getTimeColumnName() {
		return $this->TIME_COLUMN_NAME;
	}

	public function hasTimeZone($id) {
		$response = $this->getList(array(
			"id" => $id
		));
		if ($response["status"] and count($response["data"]) > 0) {
			return $response["data"][0]["with_tz"];
		}
		return null;
	}

	public function getDependencies($id, $transpose=true) {
		// mapping dependencies from timeseries to nets
		$query = "select
			t.id as timeseries_id, tmc.channel_id, c.station_config_id, sc.station_id, s.net_id 
		from
			" . $this->tablename . " t
		left join tsd_main.timeseries_mapping_channels tmc on
			t.id = tmc.timeseries_id
		left join tsd_pnet.channels c on
			tmc.channel_id  = c.id
		left join tsd_pnet.station_configs sc on
			c.station_config_id = sc.id
		left join tsd_pnet.stations s on
			sc.station_id = s.id
		left join tsd_pnet.nets n on
			s.net_id = n.id
		where t.id ='$id'";

		$result = $this->getRecordSet($query);
		
		if ($result["status"] and isset($result["data"]) and (count($result["data"]) > 0)) {

			if (!$transpose) return $result["data"];

			// transpose result and make unique id(s) for nets, channels, sensors
			$array_one = $result["data"];
			$array_two = $this->transpose($array_one);
			foreach ($array_two as $key => $item) {
				$array_two[$key] = array_unique($array_two[$key]);
			}
			return $array_two;
		}

		return null;
	}

	public function getColumnList($id, $addInfo=false) {

		$query = "with info as (
			select schema, name from " . $this->tablename . " where id = '$id'
		)
		SELECT column_name AS name, data_type AS type
		  FROM information_schema.columns
		 WHERE table_schema = (select schema from info)
		   AND table_name   = (select name from info)
		   and column_name <> '" . $this->getTimeColumnName() . "'
			 ;";

		$result = $this->getRecordSet($query);
		if ($result["status"]) {
			if ($addInfo) return $result["data"];
			$response = $this->transpose($result["data"]);
			if (array_key_exists("name", $response)) return $response["name"];
			return null;
		}
		return null;
	}

	public function getIDChannelList($id) {

		$query = "SELECT c.id, c.name, s.id AS station_id, s.name AS station_name, n.id AS net_id, n.name AS net_name " .
			" FROM " . $this->tablename . " t " .
			" INNER JOIN tsd_main.timeseries_mapping_channels tmc ON t.id = tmc.timeseries_id " . 
			" INNER JOIN tsd_pnet.channels c ON c.id = tmc.channel_id " . 
			" INNER JOIN tsd_pnet.station_configs sc ON sc.id = c.station_config_id " .
			" INNER JOIN tsd_pnet.stations s ON s.id = sc.station_id " . 
			" INNER JOIN tsd_pnet.nets n ON n.id = s.net_id " . 
			" WHERE t.id = '" . $id . "' AND t.remove_time IS NULL ";

		$result = $this->getRecordSet($query);
		if ($result["status"]) {
			$idList = array();
			foreach($result["data"] as $row) {
				array_push($idList, $row["id"]);
			}
			return $idList;
		}
		return null;
	}

	public function getCreateUser($id) {
        $query = "SELECT create_user FROM " . $this->tablename . " WHERE id = '" . $id . "'";
		$result = $this->getSingleRecord($query);
		return (
			is_array($result) and 
			$result["status"] and
			array_key_exists("data", $result) and 
			is_array($result["data"]) and 
			array_key_exists("create_user", $result["data"])
		) ? 
		$result["data"]["create_user"] : null;
    }

	// ============== Retrieve tablename by timeseries id ======================
	protected function getTablename($id) {
		$response = $this->getList(array(
			"id" => $id
		));
		if ($response["status"] and count($response["data"]) > 0) {
			return $response["data"][0]["schema"] . "." . $response["data"][0]["name"];
		}
		return null;
	}

	// ============== Get info by timeseries id ======================
	public function getInfo($id) {
		$response = $this->getList(array(
			"id" => $id
		));
		if ($response["status"] and count($response["data"]) > 0) {
			//unset($response["data"][0]["schema"]);
			//unset($response["data"][0]["name"]);
			return $response["data"][0];
		}
		return null;
	}

	// ====================================================================//
	// ******************* TIMESERIES REGISTRATION ************************//
	// ====================================================================//
	
	public function insert($input) {
		
		$next_query = "";
		$response = array(
			"status" => false,
			"rows" => null
		);

		try {
			// start transaction
			$this->myConnection->beginTransaction();
			
			// select if a view <schema>.<name> already exists
			// THE REGISTRATION OF AN EXISTING TIMESERIES IN FORM OF 
			// MATERIALIZED VIEW (created with the same getenv('TSD_DB_USER') user) IS AVAILABLE
			$next_query = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema LIKE LOWER('" . $input["schema"] . "') AND table_name LIKE LOWER('" . $input["name"] . "') AND UPPER(table_type) LIKE 'VIEW'";
			$sqlResult = $this->myConnection->query($next_query);
			$view_exists = $sqlResult->fetchColumn();
			
			if ($view_exists < 1) {
				
				// create schema
				$next_query = "CREATE SCHEMA IF NOT EXISTS " . $input["schema"];
				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute();
				
				// timezone
				$with_tz = $input["with_tz"] ? "WITH" : "WITHOUT";

				// create table
				$next_query = "CREATE TABLE IF NOT EXISTS " . $input["schema"] . "." . $input["name"] . " (" . $this->TIME_COLUMN_NAME . " TIMESTAMP $with_tz TIME ZONE UNIQUE NOT NULL, ";
					// make columns
				for($i=0; $i<count($input["columns"]); $i++) {
					$next_query .= $input["columns"][$i]["name"] . " " . $input["columns"][$i]["type"] . " NULL, ";
				}
				$next_query = rtrim($next_query, ", ");
				$next_query .= ");";
				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute();

				// create hypertable (TimescaleDB)
					// calculate chunk_time_interval
				$chunk_time_interval = $this->getChunkTimeInterval($input);
				$chunk_time_interval_string = isset($chunk_time_interval) ? ", chunk_time_interval => $chunk_time_interval" : "";
				$next_query = "SELECT create_hypertable('" . $input["schema"] . "." . $input["name"] . "','" . $this->TIME_COLUMN_NAME . "'" . $chunk_time_interval_string . ", if_not_exists => TRUE)";
				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute();
			}
			
			// insert into timeseries table
			$next_query = "INSERT INTO " . $this->tablename . " (schema, name, sampling, metadata, public, with_tz, create_user) VALUES (
				'" . $input["schema"] . "',
				'" . $input["name"]. "',
				" . $input["sampling"] . ",
				" . (isset($input["metadata"]) ? ("'" . pg_escape_string(json_encode($input["metadata"], JSON_NUMERIC_CHECK)) . "'") : "NULL") . ",
				" . ((array_key_exists("public", $input) and isset($input["public"]) and $input["public"]) ? "true" : "false") . ",
				" . ((array_key_exists("with_tz", $input) and isset($input["with_tz"]) and $input["with_tz"]) ? "true" : "false") . ",
				" . ((array_key_exists("create_user", $input) and isset($input["create_user"]) and is_numeric($input["create_user"])) ? strval($input["create_user"]) : "NULL") . "
			) ON CONFLICT (LOWER(schema), LOWER(name)) DO NOTHING";
			$stmt = $this->myConnection->prepare($next_query);
			$stmt->execute();	
			
			$response["rows"] = $stmt->rowCount();
			
			// select inserted id
			$next_query = "SELECT id FROM " . $this->tablename . " WHERE LOWER(schema) = LOWER('" . $input["schema"] . "') AND LOWER(name) = LOWER('" . $input["name"] . "')";
			$sqlResult = $this->myConnection->query($next_query);
			$inserted_id = $sqlResult->fetchColumn();
			$response["id"] = $inserted_id;
			$response["status"] = true;
			
			// insert mappings
			$input["id"] = $inserted_id;
			if ($response["rows"] > 0) {
				$mapping_result = $this->insertMappings($input);
				$response["mapping_result"] = $mapping_result;
				$response["status"] = $mapping_result["status"];
			}

			// commit
			$this->myConnection->commit();

			// send timeseries registration email if enabled
			$response["email_sent"] = $this->sendRegistrationEmail($input, $response);

			// return result
			return $response;
		}
		catch (Exception $e){
			
			// rollback
			$this->myConnection->rollback();

			return array(
				"status" => false,
				"failed_query" => $next_query,
				"error" => $e->getMessage()
			);
		}
	}

	function insertMappings($input) {
		$response = array("status" => false);
		try {
			if (isset($input["mapping"])) {
				if (isset($input["mapping"]["channel_id"])) {
					// delete old mappings, if forced
					if (isset($input["mapping"]["force"]) and ($input["mapping"]["force"] === true or $input["mapping"]["force"] === "true" or intval($input["mapping"]["force"]) === 1)) {
						$next_query = "DELETE FROM " . $this->mapping_table . " WHERE timeseries_id = '" . $input["id"] . "'"; 	
						//echo $next_query;
						$stmt = $this->myConnection->prepare($next_query);
						$stmt->execute();
						$response["channel_id"]["deleted_rows"] = $stmt->rowCount();
					}
					if(is_array($input["mapping"]["channel_id"]) and count($input["mapping"]["channel_id"]) > 0) {
						$next_query = "INSERT INTO " . $this->mapping_table . " VALUES "; 
						foreach($input["mapping"]["channel_id"] as $index => $id) {
							$next_query .= " ('" . $input["id"] . "', " . strval($id) . "), "; 	
						}
						$next_query = rtrim($next_query, ", ");
						$next_query .= " ON CONFLICT (timeseries_id, channel_id) DO NOTHING";
						//echo $next_query;
						$stmt = $this->myConnection->prepare($next_query);
						$stmt->execute();
						$response["channel_id"]["rows"] = $stmt->rowCount();
					}
				}
			}
			$response["status"] = true;
		} catch (Exception $e) {}
		return $response;
	}
	
	function getChunkTimeInterval($input) {
		
		$sampling = intval($input["sampling"]);
		//echo $sampling;
		
		$chunk_time_interval = "INTERVAL '1 day'";
		if ($sampling > 1) $chunk_time_interval = "INTERVAL '1 week'";
		if ($sampling > 60) $chunk_time_interval = "INTERVAL '1 month'";
		if ($sampling > 300) $chunk_time_interval = "INTERVAL '1 year'";
		if ($sampling >= 86400) $chunk_time_interval = "INTERVAL '20 years'";
		
		return $chunk_time_interval;
	}

	function sendRegistrationEmail($input, $response) {

		if (
			getenv("NOTIFY_TS_REG") === "0" or
			!isset($response["id"]) or
			!isset($response["rows"]) or
			$response["rows"] < 1 or
			!$response["status"]
		) return null;

		require_once('Mailer.php');

		/** invio email **/
		$subject = "NEW TS REG: " . $input["schema"] . "." . $input["name"] . " [" . $input["id"] . "]";
		$body = "<h3>A new timeseries was registered with id = <b style='color:blue'>" . $input["id"] . "</b>:</h3>";
		$body .= "<span style='background-color:green; color:white; padding:4px; font-size:16px'>" .  $input["schema"] . "." . $input["name"] . "</span><hr>";
		$body .= "<b>INPUT:</b><pre>" . json_encode($input, JSON_PRETTY_PRINT) . "</pre><hr><b>RESPONSE:</b><pre>" . json_encode($response, JSON_PRETTY_PRINT) . "</pre>";

		$mail_addresses = array();
		array_push($mail_addresses, array(
			"email" => getenv("ADMIN_EMAIL")
		));
		
		$mail_addresses_sent = Mailer::sendMailSingly_PHPMailer($mail_addresses, $subject, $body);
		
		return $mail_addresses_sent;
		
	}
	
	// ====================================================================//
	// *********************** TIMESERIES GET LIST ************************//
	// ====================================================================//
	
	public function getList($input) {
		
		$query = "SELECT t.id, t.schema, t.name, t.sampling, t.public, t.with_tz, TO_CHAR(t.first_time, '$this->OUTPUT_PSQL_ISO8601_FORMAT') AS first_time, TO_CHAR(t.last_time, '$this->OUTPUT_PSQL_ISO8601_FORMAT') AS last_time, t.last_value, t.n_samples, t.metadata " .
			" FROM " . $this->tablename . " t " .
			" LEFT JOIN tsd_main.timeseries_mapping_channels tmc ON t.id = tmc.timeseries_id " . 
			" WHERE t.remove_time IS NULL ";

		if (isset($input) and is_array($input)) { 

			if (array_key_exists("public", $input) and isset($input["public"])) {
				$query .= " AND t.public = " . ($input["public"] ? 'true' : 'false');
			}

			$query .= $this->composeWhereFilter($input, array(
				"id" => array("id" => true, "quoted" => true, "alias" => "t.id"),
				"name" => array("quoted" => true, "alias" => "t.name"),
				"metadata" => array("quoted" => true, "alias" => "t.metadata"),
				"schema" => array("quoted" => true, "alias" => "t.schema"),
				"channel_id" => array("id" => true, "quoted" => false, "alias" => "tmc.channel_id")
			));
		}

		$query .= " GROUP BY t.id";

		if (isset($input["sort_by"])) {
			$cols = explode(",", $input["sort_by"]);
			$query .= $this->composeOrderBy($cols, array(
				"id" => array("alias" => "t.id"),
				"schema" => array("alias" => "t.schema"),
				"name" => array("alias" => "t.name"),
				"sampling" => array("alias" => "t.sampling")
			));
		}
		
		//echo $query;
		return $this->getRecordSet($query);
	}

	public function getListByStationID($input) {
		
		$query = "SELECT t.id as timeseries_id, t.\"schema\" as timeseries_schema, t.\"name\" as timeseries_name, t.metadata as timeseries_metadata, c.id as channel_id, c.name as channel_name, sc.id as station_config_id, s.name as station_name " .
			" FROM (SELECT id, name FROM tsd_pnet.stations s WHERE s.id = " . $input["station_id"] . ") s " .
			" INNER JOIN tsd_pnet.station_configs sc ON sc.station_id = s.id " .
			" INNER JOIN tsd_pnet.channels c ON sc.id = c.station_config_id " . 
			" INNER JOIN tsd_main.timeseries_mapping_channels tmc ON c.id = tmc.channel_id " .			
			" INNER JOIN tsd_main.timeseries t ON tmc.timeseries_id = t.id " .
			" WHERE t.remove_time IS NULL " . 
			" ORDER BY c.id, t.schema, t.name";
		
		//echo $query;
		return $this->getRecordSet($query);
	}
	
	// ====================================================================//
	// *********************** TIMESERIES UPDATE **************************//
	// ====================================================================//
	private function quoteColumnIdentifier($identifier) {
		if (!is_string($identifier) or !preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $identifier)) {
			throw new Exception("Invalid measurement column name");
		}
		return '"' . $identifier . '"';
	}

	private function applyColumnChanges($input, $requested) {
		$hasColumnChanges = array_key_exists("column_changes", $input);
		if (!$hasColumnChanges and !array_key_exists("metadata", $input)) return array(null, 0);

		$currentColumns = $this->getColumnList($requested["id"], true);
		if (!is_array($currentColumns)) $currentColumns = array();
		$currentByName = array();
		foreach ($currentColumns as $column) {
			$currentByName[strtolower($column["name"])] = $column;
		}

		$columnChanges = array_key_exists("column_changes", $input) ? $input["column_changes"] : array();
		$renames = isset($columnChanges["rename"]) ? $columnChanges["rename"] : array();
		$drops = isset($columnChanges["drop"]) ? $columnChanges["drop"] : array();
		$additions = isset($columnChanges["add"]) ? $columnChanges["add"] : array();
		$addByName = array();
		foreach ($additions as $column) {
			if (!is_array($column) or !isset($column["name"]) or !isset($column["type"])) {
				throw new Exception("Each added column must contain name and type");
			}
			$nameKey = strtolower($column["name"]);
			$this->quoteColumnIdentifier($nameKey);
			if ($nameKey === $this->TIME_COLUMN_NAME or isset($addByName[$nameKey]) or isset($currentByName[$nameKey])) {
				throw new Exception("Added column names must be unique and must not already exist. Input: '$nameKey', AddByName: '" . implode(", ", array_keys($addByName)) . "', CurrentByName: '" . implode(", ", array_keys($currentByName)) . "'");
			}
			if (!in_array(strtolower($column["type"]), array("boolean", "smallint", "integer", "double precision", "text"), true)) {
				throw new Exception("Unsupported measurement column type");
			}
			$addByName[$nameKey] = $column;
		}

		$dropNames = array();
		foreach ($drops as $drop) {
			$drop = strtolower($drop);
			$this->quoteColumnIdentifier($drop);
			if ($drop === $this->TIME_COLUMN_NAME or !isset($currentByName[$drop]) or isset($dropNames[$drop])) {
				throw new Exception("Invalid or conflicting column drop");
			}
			$dropNames[$drop] = true;
		}

		$renameFrom = array();
		$renameTo = array();
		foreach ($renames as $rename) {
			if (!is_array($rename) or !isset($rename["from"]) or !isset($rename["to"])) {
				throw new Exception("Each rename operation must contain from and to");
			}
			$from = strtolower($rename["from"]);
			$to = strtolower($rename["to"]);
			$this->quoteColumnIdentifier($from);
			$this->quoteColumnIdentifier($to);
			if ($from === $this->TIME_COLUMN_NAME or $to === $this->TIME_COLUMN_NAME or $from === $to or isset($renameFrom[$from]) or isset($renameTo[$to])) {
				throw new Exception("Invalid or conflicting column rename");
			}
			if (!isset($currentByName[$from]) or isset($dropNames[$from]) or isset($addByName[$to])) {
				throw new Exception("Rename source must exist and cannot also be dropped or added");
			}
			if (isset($currentByName[$to]) and !isset($dropNames[$to])) {
				throw new Exception("Rename destination already exists");
			}
			if (isset($renameTo[$from])) {
				throw new Exception("Chained or cyclic column renames are not supported in one request");
			}
			$renameFrom[$from] = $to;
			$renameTo[$to] = $from;
		}
		foreach ($renameTo as $to => $from) {
			if (isset($currentByName[$to]) and isset($renameFrom[$to])) {
				throw new Exception("Chained or cyclic column renames are not supported in one request");
			}
		}

		$ddlCount = count($dropNames) + count($renameFrom) + count($addByName);
		$tableName = $this->quoteColumnIdentifier($requested["schema"]) . "." . $this->quoteColumnIdentifier($requested["name"]);
		if ($ddlCount > 0) {
			$relation = $this->myConnection->prepare("SELECT table_type FROM information_schema.tables WHERE table_schema = :schema AND table_name = :name");
			$relation->execute(array(":schema" => $requested["schema"], ":name" => $requested["name"]));
			if ($relation->fetchColumn() !== "BASE TABLE") {
				throw new Exception("Column editing is supported only for tables");
			}
		}

		foreach ($dropNames as $name => $_) {
			$this->myConnection->exec("ALTER TABLE $tableName DROP COLUMN " . $this->quoteColumnIdentifier($name));
		}
		foreach ($renameFrom as $from => $to) {
			$this->myConnection->exec("ALTER TABLE $tableName RENAME COLUMN " . $this->quoteColumnIdentifier($from) . " TO " . $this->quoteColumnIdentifier($to));
		}
		foreach ($addByName as $name => $column) {
			$this->myConnection->exec("ALTER TABLE $tableName ADD COLUMN " . $this->quoteColumnIdentifier($name) . " " . strtolower($column["type"]));
		}

		$currentMetadata = json_decode($requested["metadata"], true);
		if (!is_array($currentMetadata)) {
			$currentMetadata = array();
		}

		$metadata = array_key_exists("metadata", $input) ? $input["metadata"] : $currentMetadata;
		if (is_string($metadata)) {
			$metadata = json_decode($metadata, true);
		}
		if (!is_array($metadata)) {
			throw new Exception("Timeseries metadata must be a JSON object");
		}

		$oldMetadataColumns = array();
		if (isset($currentMetadata["columns"])
			&& is_array($currentMetadata["columns"])
		) {
			$oldMetadataColumns = $currentMetadata["columns"];
		}

		$metadataSourceColumns = array();
		if (isset($metadata["columns"])
			&& is_array($metadata["columns"])
		) {
			$metadataSourceColumns = $metadata["columns"];
		} else {
			$metadataSourceColumns = $oldMetadataColumns;
		}

		$metadataByName = array();
		foreach ($metadataSourceColumns as $column) {
			if (is_array($column)
				&& isset($column["name"])
				&& is_string($column["name"])
			) {
				$metadataByName[strtolower($column["name"])] = $column;
			}
		}
		$metadataColumns = array();
		foreach ($currentByName as $name => $physicalColumn) {
			if (isset($dropNames[$name])) continue;
			$targetName = isset($renameFrom[$name]) ? $renameFrom[$name] : $name;
			$previous = isset($metadataByName[$name]) ? $metadataByName[$name] : array();
			$metadataColumns[] = array_merge($previous, array("name" => $targetName, "type" => $physicalColumn["type"]));
		}
		foreach ($addByName as $name => $column) {
			$previous = isset($metadataByName[$name]) ? $metadataByName[$name] : array();
			$metadataColumns[] = array_merge($previous, $column, array("name" => $column["name"], "type" => strtolower($column["type"])));
		}
		$metadata["columns"] = $metadataColumns;
		$metadataJSON = json_encode($metadata, JSON_NUMERIC_CHECK);
		if ($metadataJSON === false) throw new Exception("Unable to encode timeseries metadata");

		return array($metadataJSON, $ddlCount);
	}

	public function update($input) {

		$next_query = "";
		$response = array(
			"status" => false,
			"rows" => null
		);

		try {

			// Lock the registry row before reading columns so concurrent PATCH requests serialize.
			$this->myConnection->beginTransaction();
			$lookup = $this->myConnection->prepare("SELECT id, schema, name, metadata FROM " . $this->tablename . " WHERE id = :id AND remove_time IS NULL FOR UPDATE");
			$lookup->execute(array(":id" => $input["id"]));
			$requested = $lookup->fetch(PDO::FETCH_ASSOC);
			if (!$requested) {
				$response["status"] = false;
				$response["rows"] = 0;
				$this->myConnection->rollBack();
				return $response;
			}

			list($metadataJSON, $columnRows) = $this->applyColumnChanges($input, $requested);

			// update into timeseries table
			$next_query = "UPDATE " . $this->tablename . " SET ";
			$updateParams = array();
			if (isset($metadataJSON)) {
				$next_query .= " metadata = CAST(:metadata AS jsonb), ";
				$updateParams[":metadata"] = $metadataJSON;
			}
			if (isset($input["public"])) {
				$next_query .= " public = " . ($input["public"] ? "true" : "false") . ", ";
			}  
			if (array_key_exists("update_user", $input) and isset($input["update_user"]) and is_numeric($input["update_user"])) {
				$next_query .= " update_user = " . strval($input["update_user"]) . ", ";
			}
			if (array_key_exists("update_time", $input) and isset($input["update_time"])) {
				$next_query .= " update_time = " . strval($input["update_time"]) . ", ";
			}
			// (hidden for user interface) $input["update_stats"] -> update n_samples with an estimated number (COUNT(*) MAY BE TOO SLOW)
			if (array_key_exists("update_stats", $input)) {
				$next_query .= " (first_time, last_time) = (SELECT MIN(time), MAX(time) FROM " . strval($requested["schema"]) . "." . strval($requested["name"]) . "), ";
				$next_query .= " n_samples = (
						SELECT SUM(reltuples)::bigint 
						FROM pg_class 
						WHERE relname IN (
							SELECT chunk_name
    						FROM timescaledb_information.chunks
							WHERE hypertable_schema =  '".$requested["schema"]."' AND hypertable_name = '".$requested["name"]."'
						)
					), ";
			}
			$next_query = rtrim($next_query, ", ");
			if (substr($next_query, -4) === " SET") {
				$response["rows"] = $columnRows;
			} else {
				$next_query .= " WHERE id = :id";
				$updateParams[":id"] = $input["id"];
				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute($updateParams);
				$response["rows"] = $columnRows + $stmt->rowCount();
			}

			if (isset($input["sampling"])) {
				//update into timeseries table
				$next_query = "UPDATE " . $this->tablename . " SET sampling = :sampling WHERE id = :id";
				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute(array(":sampling" => $input["sampling"], ":id" => $input["id"]));
				$response["rows"] = isset($response["rows"]) ? ($response["rows"] + $stmt->rowCount()) : $stmt->rowCount();

				// check if MATERIALIZED VIEW
				$next_query = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema LIKE LOWER('" . $requested["schema"] . "') AND table_name LIKE LOWER('" . $requested["name"] . "') AND UPPER(table_type) LIKE 'VIEW'";
				$sqlResult = $this->myConnection->query($next_query);
				$view_exists = $sqlResult->fetchColumn();
				
				if ($view_exists < 1) {
					// calculate chunk_time_interval
					$chunk_time_interval = $this->getChunkTimeInterval($input);
					$next_query = "SELECT set_chunk_time_interval('" . $requested["schema"] . "." . $requested["name"] . "', " . $chunk_time_interval . ");";
					//echo $next_query;
					$stmt = $this->myConnection->prepare($next_query);
					$stmt->execute();
				}
			}

			// insert mappings
			$mapping_result = $this->insertMappings($input);
			
			// commit
			$this->myConnection->commit();

			$response["mapping_result"] = $mapping_result;
			$response["status"] = $mapping_result["status"];

			// return result
			return $response;
		}
		catch (Exception $e){
			
			// rollback
			if ($this->myConnection->inTransaction()) $this->myConnection->rollBack();

			return array(
				"status" => false,
				"failed_query" => $next_query,
				"error" => $e->getMessage()
			);
		}
	}
	// update json metadata example
	// -- update public.timeseries set metadata = jsonb_set(metadata, '{columns,0,unit}', '"C"') WHERE id = '7c82e5bb-37c7-4195-9a64-cb389140f795';

	// ====================================================================//
	// *********************** TIMESERIES DELETE **************************//
	// ====================================================================//
	public function delete($input) {

		$next_query = "";
		$response = array(
			"status" => false,
			"rows" => null
		);

		try {

			// check if timeseries with input id exists
			$requested = $this->getList(array(
				"id" => $input["id"]
			));
			if (!$requested["status"] or count($requested["data"]) == 0) {
				$response["status"] = false;
				$response["rows"] = 0;
				return $response;
			}

			// start transaction
			$this->myConnection->beginTransaction();

			// update into timeseries table
			$original_name = $requested["data"][0]["schema"] . "." . $requested["data"][0]["name"];

			$next_query = "UPDATE " . $this->tablename . " SET 
				metadata = jsonb_set(metadata, '{_original_name}', '\"" . $original_name . "\"'::jsonb, true), 
				name = LEFT(CONCAT('_rem',to_char(timezone('utc'::text, now()), 'YYYYMMDDHH24MISS'),'_',name),63), 
				remove_user = " . strval($input["remove_user"]) . ", 
				remove_time = " . strval($input["remove_time"]) . "";

			$next_query .= " WHERE id = '" . $input["id"] . "'";
			$stmt = $this->myConnection->prepare($next_query);
			$stmt->execute();		
			$response["rows"] = $stmt->rowCount();

			if ($response["rows"] > 0) {

				// check if MATERIALIZED VIEW
				$next_query = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema LIKE LOWER('" . $requested["data"][0]["schema"] . "') AND table_name LIKE LOWER('" . $requested["data"][0]["name"] . "') AND UPPER(table_type) LIKE 'VIEW'";
				$sqlResult = $this->myConnection->query($next_query);
				$view_exists = $sqlResult->fetchColumn();
				
				if ($view_exists < 1) {
					// delete table and its chunks
					$next_query = "DROP TABLE " . $original_name . " CASCADE";
				} else {
					$next_query = "DROP VIEW " . $original_name;
				}

				$stmt = $this->myConnection->prepare($next_query);
				$stmt->execute();	
				$response["rows"] = isset($response["rows"]) ? ($response["rows"] + $stmt->rowCount()) : $stmt->rowCount();
			}

			// commit
			$this->myConnection->commit();

			$response["status"] = true;

			// return result
			return $response;
		}
		catch (Exception $e){
			
			// rollback
			$this->myConnection->rollback();

			return array(
				"status" => false,
				"failed_query" => $next_query,
				"error" => $e->getMessage()
			);
		}
	}
}
?>