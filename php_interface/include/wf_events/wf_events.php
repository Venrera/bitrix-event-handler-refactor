<?php

/**
 *	Handle add|update
 */
addEventHandler('iblock', 'OnAfterIBlockElementAdd', ['WfElementUpdate', 'statusChange']);
addEventHandler('iblock', 'OnAfterIBlockElementUpdate', ['WfElementUpdate', 'statusChange']);
addEventHandler('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', ['WfElementUpdate', 'handleSetProperties']);

addEventHandler('iblock', 'OnBeforeIBlockElementUpdate', ['WfElementUpdate', 'onBeforeUpdate']);

class WfElementUpdate {
	
	protected static $intId = null;
	protected static $intIBlockId = null;
	protected static $intStatusId = null;
	protected static $arFields = [];
	protected static $bJustCreated = false;
	protected static $arProperties = [];
	protected static $bSkipHandle = false;
	protected static $intCurrentSectionId = 0;
	protected static $article_status_before_update = null;
	
	protected static $prioritySites = ['ab', 'bc', 'ru'];
	
	protected static $arIBlockId = [111]; // List of iblocks this logic applies to
	protected static $arAllowedSectionsId = [
		112, // Recieved
		113, // Accepted
	];
	protected static $arRejectStatuses = [11, 12, 13, 14]; // Rejected statuses
	protected static $arMultipleReviewStatuses = [21, 23, 24];	// Reviewer statuses (excluding reminder statuses)
	protected static $intRejectedSectionId = 404; //Section ID for rejected 
	
	public static function P($arData, $bDie=false) {
		$strResult = "<style type='text/css'>pre {background:none repeat scroll 0 0 #FAFAFA; border-color:#AAB4BE #AAB4BE #AAB4BE #B4B4B4; border-style:dotted dotted dotted solid; border-width:1px 1px 1px 20px; font:normal 11px \"Courier New\",\"Courier\",monospace; margin:10px 0; padding:5px 0 5px 10px; position:relative; text-align:left; white-space:pre-wrap; word-break: break-all; -webkit-box-sizing:border-box; -moz-box-sizing:border-box; box-sizing:border-box;}</style>";
		if (is_array($arData) && empty($arData)) $arData = "--- Array is empty ---";
		if ($arData===false) $arData = "[false]"; elseif ($arData===true) $arData = "[true]"; elseif ($arData===null) $arData = "[null]";
		$strResult .= "<pre>".print_r($arData,true)."</pre>";
		print $strResult;
		if($bDie){
			die();
		}
	}

	public static function L($mMessage){
		if (is_array($mMessage)) { 
			$mMessage = is_bool($mMessage) ? var_dump($mMessage) : print_r($mMessage,true);
		}
		$intTime = microtime(true);
		$strMicroTime = sprintf('%06d',($intTime - floor($intTime)) * 1000000);
		$obDate = new \DateTime(date('d.m.Y H:i:s.'.$strMicroTime, $intTime));
		$strTime = $obDate->format('d.m.Y H:i:s.u');
		$strFilename = __DIR__.'/!log.txt';
		$resHandle = fopen($strFilename, 'a+');
		@flock($resHandle, LOCK_EX);
		fwrite($resHandle, '['.$strTime.'] '.$mMessage.PHP_EOL);
		@flock($resHandle, LOCK_UN);
		fclose($resHandle);
		unset($obDate, $resHandle, $intTime, $strMicroTime, $strTime);
	}
	
	public static function onBeforeUpdate(&$arFields) {
		$elementId = (int)$arFields['ID'];
	    $iblockId  = (int)$arFields['IBLOCK_ID'];

	    // Check if the element belongs to the target iblocks
	    if (!in_array($iblockId, static::$arIBlockId)) {
	        return;
	    }

        // Get the current (previous) value of the STATUS property
    	$db_props = CIBlockElement::GetProperty(
	        $iblockId,
	        $elementId,
	        ['sort' => 'asc'],
	        ['ACTIVE' => 'Y', 'CODE' => 'STATUS']
    	);

	    $old_status = null;
	    if ($ar_props = $db_props->Fetch()) {
	        $old_status = (int)$ar_props['VALUE'];
	    }

    	static::$article_status_before_update = $old_status;
	}
	
	public static function statusChange(&$arFields) {
		# Prepare
		static::$intId = (int)($arFields['ID'] ?? 0);
		static::$intIBlockId = (int)($arFields['IBLOCK_ID'] ?? 0);
		static::$arFields = $arFields;
		static::$bJustCreated = !empty($arFields['~DATE_CREATE']) && $arFields['~DATE_CREATE'] == 'now()';
		# Prevent recursion
		if(static::$bSkipHandle){
			return;
		}
		static::L("Status change:");
		# Start
		if(in_array(static::$intIBlockId, static::$arIBlockId)){
			if(static::$intId){
				# Get original element
				$arFilter = [
					'IBLOCK_ID' => static::$intIBlockId,
					'ID' => static::$intId,
				];
				$arSelect = ['NAME','ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'DATE_CREATE'];
				$resElement = \CIBlockElement::getList([], $arFilter, false, false, $arSelect);
				if($obElement = $resElement->getNextElement()){
					$arElement = $obElement->getFields();
					# Check section
					if(!in_array($arElement['IBLOCK_SECTION_ID'], static::$arAllowedSectionsId)){
						return;
					}
					# Save data to static
					static::$arProperties = $obElement->getProperties();
					static::$intStatusId = static::getStatusId();
					static::$intCurrentSectionId = (int)$arElement['IBLOCK_SECTION_ID'];
					$bSent = false;
					
					# Get author name & email, prepare fields
					//$strAuthorId = static::getPropertyValue('AUTHOR_2');
					$strAuthorId = static::$arProperties['AUTHOR_2']['VALUE'];
					$arEventFields = [];
					
					if(!$strAuthorId || !($arUser = \CUser::GetByID($strAuthorId)->Fetch()) || !$arUser['EMAIL']){//автор и почта не найдены
					return;
					}
					$arEventFields = [
								'ID' => static::$intId,
								'IBLOCK_ID' => static::$intIBlockId,
								'TITLE' => $arElement['NAME'],
								'DATE_ENTER' => $arElement['DATE_CREATE'],
								'ENTERED_BY_NAME' => trim($arUser['NAME'].' '.$arUser['SECOND_NAME']),
								'ENTERED_BY_EMAIL' => $arUser['EMAIL'],
							];
					
					//deal with statuses		
					if(static::$intStatusId && (int)static::$article_status_before_update !== (int)static::$arProperties['STATUS']['VALUE']){
							# Send email
								if(in_array(static::$intStatusId, static::$arMultipleReviewStatuses)){//a few letters to revisor
									$arRevisorsId = static::$arProperties['REZENZENTI']['VALUE'] ?? [];
									foreach((array)$arRevisorsId as $intRevisorId){
										$fields = $arEventFields;
										
										if(!$intRevisorId){continue;}
										if($arUser = \CUser::GetByID($intRevisorId)->Fetch()){
										$fields['REZENZENTI_NAME'] = trim($arUser['NAME'].' '.$arUser['SECOND_NAME']);
										$fields['REZENZENTI_EMAIL'] = $arUser['EMAIL'];
										if(empty($arUser['EMAIL'])){continue;}
										
										static::L("letter sent to ");
										static::L($fields['REZENZENTI_EMAIL']);
									    static::sendStatusMail($fields);
										}
									}
								}
								else if(static::$intStatusId == 14){//a few letters to 2nd round reviewer
									$arRevisorsId =  static::$arProperties['REZENZENTI_2']['VALUE'] ?? [];
									foreach((array)$arRevisorsId as $intRevisorId){
										$fields = $arEventFields;
										
										if(!$intRevisorId){continue;}
										if($arUser = \CUser::GetByID($intRevisorId)->Fetch()){
										$fields['REZENZENTI_NAME'] = trim($arUser['NAME'].' '.$arUser['SECOND_NAME']);
										$fields['REZENZENTI_EMAIL'] = $arUser['EMAIL'];
										if(empty($arUser['EMAIL'])){continue;}
										
										static::L("letter sent");
									    static::sendStatusMail($fields);
										}
									}
								}
								else{
									static::sendStatusMail($arEventFields);
									if(in_array(static::$intStatusId, static::$arRejectStatuses)){
									static::rejectArticle();}
								}
								$bSent = true;
					}
					# Event: WF_NEW_IBLOCK_ELEMENT
					if(!$bSent && static::$bJustCreated && $arFields['CREATED_BY']){
						# Get author name & email
						if($arUser = static::getUser($arFields['CREATED_BY'])){
							# Send email
							$arEventFields = [
								'ID' => static::$intId,
								'IBLOCK_ID' => static::$intIBlockId,
								'IBLOCK_TYPE' => $arFields['IBLOCK_TYPE_ID'],
								'SECTION_ID' => '',
								'ADMIN_EMAIL' => \Bitrix\Main\Config\Option::get('main', 'email_from'),
								'STATUS_ID' => static::$intStatusId,
								'STATUS_TITLE' => static::getStatusName(),
								'DATE_CREATE' => (new \Bitrix\Main\Type\Date)->format('d.m.Y'),
								'CREATED_BY_ID' => $arFields['CREATED_BY'],
								'CREATED_BY_NAME' => $arUser['NAME'],
								'CREATED_BY_EMAIL' => $arUser['EMAIL'],
								'TITLE' => $arFields['NAME'],
							];
							$arFiles = [];
							static::getAdditionalMacros($arEventFields, $arFiles);
							$arEvent = [
								'EVENT_NAME' => 'WF_NEW_IBLOCK_ELEMENT',
								'C_FIELDS' => $arEventFields,
								'LID' => static::SITE_ID(),
							];
							if(!empty($arFiles)){
								$arEvent['FILE'] = $arFiles;
							}
							static::send($arEvent);
							$bSent = true;
						}
					}
				}
			}
		}
	}
	
	protected static function sendStatusMail($arEventFields)
	{
    $arFiles = [];
    static::getAdditionalMacros($arEventFields, $arFiles);

    $arEvent = [
        'EVENT_NAME' => 'WF_STATUS_CHANGE_'.static::$intStatusId,
        'C_FIELDS' => $arEventFields,
        'LID' => static::SITE_ID(),
    ];
	if(!empty($arFiles)){
        $arEvent['FILE'] = $arFiles;
    }
	static::L("SendMail:");
	static::L($arEvent);
    static::send($arEvent);
}
	
	/**
	 *	Wrapper for Event::send 
	 */
	protected static function send($arEvent){
		if($_COOKIE['WD'] == 'Y'){
			static::L($arEvent);
			return;
		}
		static::L($arEvent);
		static::L($arEvent['C_FIELDS']);
		return \Bitrix\Main\Mail\Event::send($arEvent);
	}
	
	/**
	 *	Get status id from linked element
	 */
	protected static function getStatusId(){
		$intResult = false;
		$arProperty = static::$arProperties['STATUS'];
		if($arProperty['VALUE']){
			$arFilter = ['IBLOCK_ID' => $arProperty['LINK_IBLOCK_ID'], 'ID' => $arProperty['VALUE']];
			$resElement = \CIBlockElement::getList([], $arFilter, false, false, ['ID', 'PROPERTY_STATUS_ID_ARTICLE']);
			if($arElement = $resElement->getNext()){
				$intResult = static::$intStatusId = $arElement['PROPERTY_STATUS_ID_ARTICLE_VALUE'];
			}
		}
		return $intResult;
	}
	
	/**
	 *	Get status name (for email only)
	 */
	protected static function getStatusName(){
		$strResult = '';
		$arProperty = static::$arProperties['STATUS'];
		if($arProperty['VALUE']){
			$arFilter = ['IBLOCK_ID' => $arProperty['LINK_IBLOCK_ID'], 'ID' => $arProperty['VALUE']];
			$resElement = \CIBlockElement::getList([], $arFilter, false, false, ['ID', 'NAME']);
			if($arElement = $resElement->getNext()){
				$strResult = $arElement['NAME'];
			}
		}
		return $strResult;
	}
	
	/**
	 *	Get user by id
	 */
	protected static function getUser($intUserId){
		$arUser = \CUser::getList($by='ID', $order='ASC', ['ID' => $intUserId])->fetch();
		if(strlen($arUser['SECOND_NAME'])){
			$arUser['NAME'] = sprintf('%s %s', $arUser['NAME'], $arUser['SECOND_NAME']);
		}
		return $arUser;
	}
	
	/**
	 *	Get property value from fields
	 */
	protected static function getPropertyValue($strPropertyCode, $bRaw=false){
		$strKey = ($bRaw ? '~' : '').'VALUE';
		if(static::$arProperties[$strPropertyCode][$strKey]){
			return static::$arProperties[$strPropertyCode][$strKey];
		}
		#
		$mResult = null;
		if(is_array(static::$arFields['PROPERTY_VALUES'])){
			$arValue = static::$arFields['PROPERTY_VALUES'][static::$arProperties[$strPropertyCode]['ID']];
			if(is_array($arValue)){
				$mResult = array_column($arValue, 'VALUE');
				$mResult = array_filter($mResult, 'strlen');
				if(count($mResult) == 1){
					$mResult = reset($mResult);
				}
			}
		}
		return $mResult;
	}
	
	/**
	 *	Get site id for iblock (numeric)
	 */
	protected static function SITE_ID(){
		$arSites = [];
		$siteId = SITE_ID;
		
		$resSites = \CIBlock::getSite(static::$intIBlockId);
		while($arSite = $resSites->fetch()){
				$arSites[] = $arSite['LID'];
		}
		foreach (static::$prioritySites as $prioritySite) {
			if (in_array($prioritySite, $arSites)) {
			  $siteId = $prioritySite;
			  break;
			}
		}
		if (!$siteId && !empty($arSites)) {
			$siteId = $arSites[0];
		}
		return $siteId;
	}
	
	/**
	 *	Get additional macros for email
	 */
	protected static function getAdditionalMacros(&$arEventFields, &$arFiles)	{
		$bResult = true;
		switch(static::$intStatusId){
			case 2:
				static::addMacrosRedaktor($arEventFields);
				static::addArticleAndAnswerUrls($arEventFields);
			case 12:
				$arEventFields['PLAGIAT'] = static::getPropertyValue('ANTIPLAGIAT');
				break;
			case 21:
				static::addMacrosRedaktor($arEventFields);
				static::addArticleFile($arFiles, 'ARTICLE_3');
				break;
			case 22:
				$arEventFields['EMAILDATE'] = (new \Bitrix\Main\Type\Date)->format('d.m.Y');
				break;
			case 23:
				static::addArticleAndAnswerUrls($arEventFields);
				break;
			case 32:
				if(!static::addMacrosRezenzii($arEventFields)){
					$bResult = false;
				}
				break;
			case 33:
				static::addMacrosRedaktor($arEventFields);
				break;
			case 100:
				$arEventFields['CREATED_BY_NAME'] = $arEventFields['ENTERED_BY_NAME'];
				$arEventFields['CREATED_BY_EMAIL'] = $arEventFields['ENTERED_BY_EMAIL'];
				$arEventFields['TITLE'] = $arEventFields['TITLE'];
				$arEventFields['DATE_CREATE'] = (new \Bitrix\Main\Type\Date)->format('d.m.Y');
				break;
		}
		return $bResult;
	}
	
	protected static function addArticleFile(&$arFiles, $arKeys=false){
		$arFileProps = is_array($arKeys) ? $arKeys : [$arKeys];
		foreach($arFileProps as $key){
			$mFile = static::getPropertyValue($key);
			if(is_array($mFile)){
				foreach($mFile as $intFileId){
					$arFiles[] = $intFileId;
				}
			}
			elseif(is_numeric($mFile)){
				$arFiles[] = $mFile;
			}
		}
	}
	
	/**
	 *	Add macros: ARTICLE2, RESPONSE
	 */
	protected static function addArticleAndAnswerUrls(&$arEventFields){
		$arFileProps = [
			'ARTICLE_2' => 'ARTICLE2',
			'ANSWER' => 'RESPONSE',
		];
		$intSiteId = static::SITE_ID();
		
		$strScheme = 'http://';
		if($arSite = \CSite::getList($by='ID', $order='ASC', ['ID' => static::SITE_ID()])->fetch()){
			foreach($arFileProps as $strPropertyCode => $strEmailField){
				$mFile = static::getPropertyValue($strPropertyCode);
				if(is_array($mFile)){
					foreach($mFile as $intFileId){
						if($intFileId){
							$arEventFields[$strEmailField] = $strScheme.$arSite['SITE_NAME'].\CFile::getPath($intFileId);
						}
					}
				}
				elseif(is_numeric($mFile)){
					if($mFile){
						$arEventFields[$strEmailField] = $strScheme.$arSite['SITE_NAME'].\CFile::getPath($mFile);
					}
				}
			}
		}
	}
	
	/**
	 *	Add macros: REDAKTOR_SHEF_EMAIL, REDAKTOR_NAME, REDAKTOR_EMAIL
	 */
	protected static function addMacrosRedaktor(&$arEventFields){
		$intValue = static::getPropertyValue('REDAKTOR_SHEF');
		if($intValue && $arUser = static::getUser($intValue)){
			$arEventFields['REDAKTOR_SHEF_EMAIL'] = $arUser['EMAIL'];
		}
		$intValue = static::getPropertyValue('REDAKTOR');
		if($intValue && $arUser = static::getUser($intValue)){
			$arEventFields['REDAKTOR_NAME'] = $arUser['NAME'];
			$arEventFields['REDAKTOR_EMAIL'] = $arUser['EMAIL'];
		}
	}
	
	/**
	 *	Handle set props
	 */
	public static function handleSetProperties($intElementId, $intIBlockId, $arValues, $arFlags=array()){
		 $arFields = [
        'ID' => $intElementId,
        'IBLOCK_ID' => $intIBlockId,
        'PROPERTY_VALUES' => $arValues,
    ];

    static::statusChange($arFields);
	}
	
	/**
	 *	Add macros: OCENKA_ITOG_1, OCENKA_ITOG_2, COMMENT_AUTHOR_1, COMMENT_AUTHOR_2
	 */
	protected static function addMacrosRezenzii(&$arEventFields){
		$arEventFields['ID'] = static::$intId;
		$arSort = ['ID' => 'DESC'];
		$arFilter = ['IBLOCK_ID' => 222, 'PROPERTY_ARTICLE' => static::$intId, 'ACTIVE' => 'Y'];
		$arNavParams = ['nTopCount' => 2];
		$arSelect = ['ID', 'NAME', 'PROPERTY_OCENKA_ITOG', 'PROPERTY_COMMENT_AUTHOR'];
		$resReviews = \CIBlockElement::getList($arSort, $arFilter, false, $arNavParams, $arSelect);
		$intIndex = 0;
		while($arReview = $resReviews->fetch()){
			$intIndex++;
			$strValue = preg_replace('#^\d\.\s#', '', $arReview['PROPERTY_OCENKA_ITOG_VALUE']);
			$strValue = strlen($strValue) ? $strValue : '-';
			$strComment = $arReview['PROPERTY_COMMENT_AUTHOR_VALUE'];
			$strComment = strlen($strComment) ? $strComment : '-';
			$arEventFields['OCENKA_ITOG_'.$intIndex] = $strValue;
			$arEventFields['COMMENT_AUTHOR_'.$intIndex] = $strComment;
		}
		return $intIndex == 2;
	}
	
	/**
	 *	Actions on reject
	 */
	protected static function rejectArticle(){
		# Remove article file
		$strPropCode = 'ARTICLE';
		$arFilter = ['CODE' => $strPropCode, 'EMPTY' => 'N'];
		if($arProp = \CIBlockElement::getProperty(static::$intIBlockId, static::$intId, [], $arFilter)->fetch()){
			if($arProp['PROPERTY_VALUE_ID']) {
				$arValue = [
					$arProp['PROPERTY_VALUE_ID'] => ['VALUE' => ['del' => 'Y']],
				];
				\CIBlockElement::setPropertyValuesEx(static::$intId, static::$intIBlockId, [$strPropCode => $arValue]);
			}
		}
		# Move to section 'Rejected'
		$sectionIds = [];

		$res = \CIBlockElement::GetElementGroups(static::$intId, true);
		while ($arGroup = $res->Fetch()) {
			$sectionIds[] = (int)$arGroup['ID'];
			}

		if (!in_array((int)static::$intRejectedSectionId, $sectionIds, true)) {
		\CIBlockElement::SetElementSection(static::$intId, [static::$intRejectedSectionId]);
		}
		static::$bSkipHandle = true;
		}
}
