<?php

/**
 *	Handle add|update
 */
addEventHandler('iblock', 'OnAfterIBlockElementAdd', ['WfElementUpdate', 'sendMailStatus']);
addEventHandler('iblock', 'OnAfterIBlockElementUpdate', ['WfElementUpdate', 'sendMailStatus']);
addEventHandler('iblock', 'OnAfterIBlockElementSetPropertyValuesEx', ['WfElementUpdate', 'handleSetProperties']);

class WfElementUpdate {
	
	protected static $intId = null;
	protected static $intIBlockId = null;
	protected static $intStatusId = null;
	protected static $arFields = [];
	protected static $bJustCreated = false;
	protected static $arProperties = [];
	protected static $bSkipHandle = false;
	
	protected static $arIBlockId = [111]; // List of iblocks this logic applies to
	protected static $arAllowedSectionsId = [
		112, // Recieved
		113, // Accepted
	];
	protected static $arRejectStatuses = [11, 12, 13, 14]; // Rejected statuses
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
			$mMessage = print_r($mMessage,true);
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
	
	public static function sendMailStatus(&$arFields) {
		# Prepare
		static::$intId = $arFields['ID'];
		static::$intIBlockId = $arFields['IBLOCK_ID'];
		static::$arFields = $arFields;
		static::$bJustCreated = $arFields['~DATE_CREATE'] == 'now()';
		# Prevent recursion
		if(static::$bSkipHandle){
			return;
		}
		# Start
		if(in_array(static::$intIBlockId, static::$arIBlockId)){
			if(static::$intId && is_array($arFields['PROPERTY_VALUES']) && !empty($arFields['PROPERTY_VALUES'])){
				# Get original element
				$arFilter = [
					'IBLOCK_ID' => static::$intIBlockId,
					'ID' => static::$intId,
				];
				$arSelect = ['ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'PROPERTY_ARTICLE_2', 'PROPERTY_ANSWER'];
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
					$bSent = false;
					if(static::$intStatusId){
						# Get author name & email
						$strAuthorId = static::getPropertyValue('AUTHOR_2');
						if($strAuthorId && $arUser = static::getUser($strAuthorId)){
							# Send email
							$arEventFields = [
								'ID' => static::$intId,
								'IBLOCK_ID' => static::$intIBlockId,
								'TITLE' => $arFields['NAME'],
								'ENTERED_BY_NAME' => $arUser['NAME'],
								'ENTERED_BY_EMAIL' => $arUser['EMAIL'],
							];
							$arFiles = [];
							if(static::getAdditionalMacros($arEventFields, $arFiles)){
								$arEvent = [
									'EVENT_NAME' => 'WF_STATUS_CHANGE_'.static::$intStatusId,
									'C_FIELDS' => $arEventFields,
									'LID' => static::getIBlockLid($arFields['IBLOCK_ID']),
								];
								if(!empty($arFiles)){
									$arEvent['FILE'] = $arFiles;
								}
								static::send($arEvent);
							}
							$bSent = true;
						}
						if(static::$intStatusId == 21){
							$arRevisorsId = static::getPropertyValue('REZENZENTI');
							if(is_array($arRevisorsId)){
								foreach($arRevisorsId as $intRevisorId){
									if($intRevisorId && $arRevisor = static::getUser($intRevisorId)){
										$arAnnotation = static::getPropertyValue('Abstract', true);
										$arEventFields = [
											'ID' => $arFields['ID'],
											'DATE_ENTER' => (new \Bitrix\Main\Type\Date)->format('d.m.Y'),
											'TITLE' => $arFields['NAME'],
											'ABSTRACT' => $arAnnotation['TEXT'],
											'REDAKTOR_NAME' => $arRevisor['NAME'],
											'REZENZENTI_REDAKTOR_EMAIL' => $arRevisor['EMAIL'],
										];
										$arFiles = [];
										if(static::getAdditionalMacros($arEventFields, $arFiles)){
											$arEvent = [
												'EVENT_NAME' => 'WF_STATUS_CHANGE_'.static::$intStatusId,
												'C_FIELDS' => $arEventFields,
												'LID' => static::getIBlockLid($arFields['IBLOCK_ID']),
											];
											if(!empty($arFiles)){
												$arEvent['FILE'] = $arFiles;
											}
											static::send($arEvent);
										}
									}
								}
							}
						}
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
								'LID' => static::getIBlockLid($arFields['IBLOCK_ID']),
							];
							if(!empty($arFiles)){
								$arEvent['FILE'] = $arFiles;
							}
							static::send($arEvent);
							$bSent = true;
						}
					}
					# Do actions on reject
					if(in_array(static::$intStatusId, static::$arRejectStatuses)){
						static::rejectArticle();
					}
				}
			}
		}
	}
	
	/**
	 *	Wrapper for Event::send 
	 */
	protected static function send($arEvent){
		if($_COOKIE['WD'] == 'Y'){
			static::L($arEvent);
			return;
		}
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
	protected static function getIBlockLid(){
		//return 'vu';
		$strLastSiteId = false;
		$resSites = \CIBlock::getSite(static::$intIBlockId);
		while($arSite = $resSites->fetch()){
			if(is_numeric($arSite['LID'])){
				return $arSite['LID'];
			}
			$strLastSiteId = $arSite['LID'];
		}
		return $strLastSiteId;
	}
	
	/**
	 *	Get additional macros for email
	 */
	protected static function getAdditionalMacros(&$arEventFields, &$arFiles)	{
		$bResult = true;
		switch(static::$intStatusId){
			case 12:
				$arEventFields['PLAGIAT'] = static::getPropertyValue('ANTIPLAGIAT');
				break;
			case 14:
				static::addMacrosRedaktor($arEventFields);
				static::addArticleFile($arFiles, 'ARTICLE_3');
				break;
			case 22:
				$arEventFields['EMAILDATE'] = (new \Bitrix\Main\Type\Date)->format('d.m.Y');
				break;
			case 23:
				static::addMacrosRevisor($arEventFields);
				break;
			case 24:
				static::addMacrosRevisor($arEventFields);
				static::addArticleAndAnswerUrls($arEventFields);
				break;
			case 14:
				static::addMacrosRevisor($arEventFields);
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
	
	/**
	 *	Add macros: REVISOR, REVISOR_BY_EMAIL
	 */
	protected static function addMacrosRevisor(&$arEventFields){
		$arRevisorName = [];
		$arRevisorEmail = [];
		$arRevisorsId = static::getPropertyValue('REZENZENTI');
		if(!empty($arRevisorsId)){
			$resRevisors = \Bitrix\Main\UserTable::getList([
				'filter' => ['ID' => $arRevisorsId],
				'select' => ['ID', 'NAME', 'EMAIL'],
			]);
			while($arRevisor = $resRevisors->fetch()){
				$arRevisorName[] = $arRevisor['NAME'];
				$arRevisorEmail[] = $arRevisor['EMAIL'];
			}
		}
		$arEventFields['REVISOR'] = implode(', ', $arRevisorName);
		$arEventFields['REVISOR_BY_EMAIL'] = implode(', ', $arRevisorEmail);
	}
	
	/**
	 *	Add files as attachments
	 */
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
		$intSiteId = static::getIBlockLid();
		
		$strScheme = 'http://';
		if($arSite = \CSite::getList($by='ID', $order='ASC', ['ID' => static::getIBlockLid()])->fetch()){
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
		if(in_array($intIBlockId, static::$arIBlockId)){
			if($arValues['STATUS'] > 0){
				$arFilter = ['IBLOCK_ID' => 222, 'ID' => $arValues['STATUS']];
				$arSelect = ['ID', 'NAME', 'PROPERTY_STATUS_ID_ARTICLE'];
				$resStatus = \CIBlockElement::getList([], $arFilter, false, false, $arSelect);
				if($arStatus = $resStatus->fetch()){
					$intStatusId = $arStatus['PROPERTY_STATUS_ID_ARTICLE_VALUE'];
					$arFilter = [
						'IBLOCK_ID' => $intIBlockId,
						'ID' => $intElementId,
					];
					$resElement = \CIBlockElement::getList([], $arFilter);
					if($obElement = $resElement->getNextElement()){
						$bHandled = false;
						$arElement = $obElement->getFields();
						$arProperties = $obElement->getProperties();
						$intUserId = $arElement['CREATED_BY'];
						$arUser = static::getUser($intUserId);
						$arEventFields = [
							'ID' => $arElement['ID'],
							'TITLE' => $arElement['NAME'],
							'ENTERED_BY_ID' =>  $arElement['NAME'],
							'ENTERED_BY_EMAIL' => $arUser['EMAIL'],
							'ENTERED_BY_NAME' => $arUser['NAME'],
							'DATE_ENTER' => (new \Bitrix\Main\Type\Date)->format('d.m.Y'),
						];
						$arFiles = [];
						switch($intStatusId){
							case '2': // Modified by author
								$bHandled = true;
								if($arProperties['REDAKTOR_SHEF']['VALUE'] > 0){
									$arEditor = static::getUser($arProperties['REDAKTOR_SHEF']['VALUE']);
									if($arEditor){
										$arEventFields['REDAKTOR_NAME'] = $arEditor['NAME'];
										$arEventFields['REDAKTOR_EMAIL'] = $arEditor['EMAIL'];
									}
								}
								if($arValues['ARTICLE_2']['error'] == '0' && $arProperties['ARTICLE_2']['VALUE'] > 0){
									$arFiles[] = $arProperties['ARTICLE_2']['VALUE'];
								}
								break;
						}
						if($bHandled){
							$arEvent = [
								'EVENT_NAME' => 'WF_STATUS_CHANGE_'.$intStatusId,
								'C_FIELDS' => $arEventFields,
								'LID' => static::getIBlockLid($arElement['IBLOCK_ID']),
							];
							if(!empty($arFiles)){
								$arEvent['FILE'] = $arFiles;
							}
							static::send($arEvent);
						}
					}
				}
			}
		}
	}
	
	/**
	 *	Add macros: OCENKA_ITOG_1, OCENKA_ITOG_2, COMMENT_AUTHOR_1, COMMENT_AUTHOR_2
	 */
	protected static function addMacrosRezenzii(&$arEventFields){
		$arEventFields['ID'] = static::$intId;
		$arSort = ['ID' => 'DESC'];
		$arFilter = ['IBLOCK_ID' => '23', 'PROPERTY_ARTICLE' => static::$intId, 'ACTIVE' => 'Y'];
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
		static::$bSkipHandle = true;
		$obElement = new \CIBlockElement;
		$obElement->update(static::$intId, ['IBLOCK_SECTION_ID' => static::$intRejectedSectionId]);
		static::$bSkipHandle = false;
	}
}
