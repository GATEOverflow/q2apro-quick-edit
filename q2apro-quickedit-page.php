<?php

/*
   Plugin Name: Quick Edit
   Plugin URI: http://www.q2apro.com/plugins/quick-edit
   Plugin Description: Update all question titles and tags quickly on one page and save hours of time
   Plugin Version: 1.0
   Plugin Date: 2014-02-13
   Plugin Author: q2apro.com
   Plugin Author URI: http://www.q2apro.com
   Plugin Minimum Question2Answer Version: 1.5
   Plugin Update Check URI: http://www.q2apro.com/pluginupdate?id=20

   Licence: Copyright © q2apro.com - All rights reserved

 */

class q2apro_quickedit {

	var $directory;
	var $urltoroot;

	function load_module($directory, $urltoroot)
	{
		$this->directory=$directory;
		$this->urltoroot=$urltoroot;
	}

	// for display in admin interface under admin/pages
	function suggest_requests() 
	{	
		return array(
			array(
				'title' => 'Quick Categorize', // title of page
				'request' => 'quickedit', // request name
				'nav' => 'F', // 'M'=main, 'F'=footer, 'B'=before main, 'O'=opposite main, null=none
			),
		);
	}

	// for url query
	function match_request($request)
	{
		if ($request=='quickedit') {
			return true;
		}

		return false;
	}
	function tags_selectspec($min)
		/*
		   Return the selectspec to retrieve all the tags and their ids having a min count of $min
		 */
	{
		$count=QA_DB_RETRIEVE_COMPLETE_TAGS;
		return array(
			'columns' => array('word',  '^words.wordid as wordid'),
			'source' => '^words JOIN (SELECT wordid FROM ^words WHERE tagcount>='.$min.' ORDER BY tagcount DESC) y ON ^words.wordid=y.wordid order by word',
			'arguments' => null,
			'arraykey' => 'word',
			'arrayvalue' => 'word',
			'sort' => 'word',
		);
	}

	private function build_category_tag_indexes()
	{
		require_once QA_PLUGIN_DIR . 'q2a-tagging-tools/qa-tt-helper.php';
		qa_tt_helper::ensure_hierarchy_table();

		$categoryRows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT categoryid, tags FROM ^categories WHERE tags <> "" ORDER BY categoryid'
		));
		$categoryByTag = [];
		foreach ($categoryRows as $category) {
			$tag = strtolower(trim($category['tags']));
			if ($tag !== '' && !isset($categoryByTag[$tag])) {
				$categoryByTag[$tag] = (int)$category['categoryid'];
			}
		}

		$relationRows = qa_db_read_all_assoc(qa_db_query_sub(
			'SELECT parent.word AS parent_tag, child.word AS child_tag '
			. 'FROM ^tag_hierarchy h '
			. 'JOIN ^words parent ON parent.wordid = h.parent_wordid '
			. 'JOIN ^words child ON child.wordid = h.child_wordid'
		));
		$parentsByChild = [];
		foreach ($relationRows as $relation) {
			$parentsByChild[strtolower($relation['child_tag'])][] = strtolower($relation['parent_tag']);
		}

		return ['category_by_tag' => $categoryByTag, 'parents_by_child' => $parentsByChild];
	}

	private function find_category_for_tag($tag, array $indexes)
	{
		$frontier = [strtolower(trim($tag))];
		$visited = [];
		while ($frontier) {
			$next = [];
			foreach ($frontier as $candidate) {
				if (isset($visited[$candidate])) {
					continue;
				}
				$visited[$candidate] = true;
				if (isset($indexes['category_by_tag'][$candidate])) {
					return $indexes['category_by_tag'][$candidate];
				}
				foreach ($indexes['parents_by_child'][$candidate] ?? [] as $parentTag) {
					if (!isset($visited[$parentTag])) {
						$next[] = $parentTag;
					}
				}
			}
			$frontier = array_values(array_unique($next));
		}
		return null;
	}

	function tagform()
	{
		require_once QA_INCLUDE_DIR.'db/selects.php';
		$mintags = 1;
		$tags=qa_db_single_select($this->tags_selectspec($mintags));
		$fields = array();
		$selected_tags = qa_post_array('tagstring'); // Get selected tags from POST
		$selected_tags = is_array($selected_tags) ? $selected_tags : array();

		$fields[] = array(
			'label' => 'Tags to fetch Post-IDs',
			'type' => 'custom',
			'html' => '<select id="tag_selector" name="tagstring[]" class="col" multiple size="25" onchange="dosubmit(this)">'
			. implode('', array_map(function ($tag) use ($selected_tags) {
				$selected = in_array($tag, $selected_tags) ? ' selected' : '';
				return '<option value="' . htmlspecialchars($tag) . '"' . $selected . '>' . htmlspecialchars($tag) . '</option>';
			}, $tags)) .
			'</select>',
		);

/*		$fields[] = array(
			'label' => 'Tag to fetch Post-IDs',
			'type'=>'custom',
			'tags' => "id='tag_selector' name='tagstring' class='col' onchange='dosubmit(this)'",
			'options' => $tags,
);*/
		$userlevel = qa_get_logged_in_level();
		if($userlevel >= QA_USER_LEVEL_EDITOR) {
			$fields[] = array(
				'label' => 'Change already updated category to new one as per tag',
				'note' => 'If unchecked change is limited to uncategorized and in categories: Others, Unknown Category and new',
				'type'=>'checkbox',
				'tags' => "id='force' name='force' class='col'",
				'value' => "",
			);
		}
		$fields[] = array(
			'label' => 'Convert image to text',
			'note' => 'If checked will try to append the image text to question content',
			'type'=>'checkbox',
			'tags' => "id='ocr' name='ocr' class='col'",
			'value' => "",
		);
		$fields[] = array(
			'label' => 'Update tags using openai',
			'note' => 'If checked will update the question tags using openai',
			'type'=>'checkbox',
			'tags' => "id='openai_tagging' name='openai_tagging' class='col'",
			'value' => "",
		);
		$fields[] = array(
			'label' => 'Allow new tags from openai',
			'note' => 'If checked may add new tags to the site',
			'type'=>'checkbox',
			'tags' => "id='openai_addnewtags' name='openai_addnewtags' class='col'",
			'value' => "",
		);
		$fields[] = array(
			'label' => 'OpenAI mode: exclude questions with this many tags or more',
			'type'=>'number',
			'tags' => "id='min_tags' name='min_tags'",
			'value' => '3',
			'note' => 'Applies only when "Update tags using OpenAI" is checked. Does not affect normal category filtering.',
		);


		$ok = qa_get('ok')?qa_get('ok'):null;

		return array(
			'ok' => ($ok && !isset($error)) ? $ok : null,

			'fields' => $fields,
			'tags' => " action='".qa_self_html()."' method='post'",
			'title' => 'Select a tag to do Category Update',
			'style' => 'wide',
			'buttons' => array(
				array(
					'label' => 'Submit',
					'tags' => 'NAME="changesubmit" id="submit_button"',
					' value' => 'Submit',
				),
			),
		);


	}

	function openai_process_post($postid, $content, $title, $tags, $allow_new_tags=False) {

		$message = array();
		$message['title'] = $title;
		$message['tags'] = $tags;
		$message['content'] = $content;
		$newtags = qa_tag_review_call_openai($message, False, $allow_new_tags);
		if($newtags && ($newtags !== $tags) && ($newtags != '')) {
			$newtags = preg_replace('/^.*?:/', '', $newtags);
			if($tags) {
				$newtags = $tags.','.$newtags;
			}
			$newtags = implode(',', array_unique(array_filter(array_map('trim', explode(',', $newtags)), 'strlen')));
			// applied directly below, so log it as already approved rather than pending review
			qa_db_query_sub(
				'INSERT INTO ^tag_suggestions (postid, suggested_tags, status, created) VALUES (#, $, \'approved\', NOW())',
					$postid, $newtags
			);
			//file_put_contents("/tmp/openaiout.txt", "quickedit ".$title."..".$newtags, FILE_APPEND | LOCK_EX);
			qa_post_set_content($postid, null, null, null, $newtags, null,null, qa_get_logged_in_userid(), null, null);

/*			$query=" select postid from ^posts where postid in (select postid from ^posts where categoryid is null or categoryid in(select categoryid from ^categories where title like 'Others' or title like 'Unknown Category' or title like 'new' or title like 'Yet to be categorized' )) and postid = #";// and categoryid =6";
			$result = qa_db_read_one_value(qa_db_query_sub($query, $postid), true);
			if($result) */
			{
				//echo $result;
				$newtag = qa_tag_review_call_openai($message, true);//update category
				if($newtag) {
					$newtag = preg_replace('/^.*?:/', '', $newtag);
					//echo($newtag);
					$query = "select categoryid from ^categories where tags = $";
					$categoryid = qa_db_read_one_value(qa_db_query_sub($query, $newtag), true);
					if($categoryid) {
						//echo $categoryid;
						qa_post_set_category($postid, $categoryid,qa_get_logged_in_userid());
						return 1;

					}
				}
			}

		}
		return 0;
	}

	function openai_process_tags($tag, $min_tags) {
		$num_commas = $min_tags - 1;
		$query = "select b.postid,b.content,b.tags,b.title from ^posttags a,^posts b  where a.postid = b.postid and wordid = (select wordid from ^words WHERE  word = '".qa_strtolower($tag)."')  AND LENGTH(b.tags) - LENGTH(REPLACE(b.tags, ',', '')) < $num_commas  ";
		//      error_log($query);

		$result = qa_db_query_sub($query);
		$posts = qa_db_read_all_assoc($result);
		$count = 0;
		foreach ($posts as $post) {
			$postid = $post['postid'];
			$content = $post['content'];
			$title = $post['title'];
			$tags = $post['tags'];
			$count += $this-> openai_process_post($postid, $content, $title, $tags);
			sleep(1);
			//if($count > 10) break;
		}
		return $count;
	}


	function process_submit_ocr($tag) {
		mathpix_process_ocr($tag, true);
	}
	function mysorttitle($a, $b){
		//return strcmp($a['postid'], $b['postid']);
		$a_split = explode(":", $a['title']);
		$b_split = explode(":", $b['title']);
		if(!strcmp(trim($a_split[0]), trim($b_split[0])) && count($a_split) > 1 && count($b_split) > 1) return trim($a_split[1]) > trim($b_split[1]);
		return strcmp(trim($a_split[0]), trim($b_split[0]));
	}

	function process_request($request) {
		if(qa_opt('q2apro_quickedit_enabled')!=1) {
			$qa_content=qa_content_prepare();
			$qa_content['error'] = '<div>'.qa_lang_html('q2apro_quickedit_lang/plugin_disabled').'</div>';
			return $qa_content;
		}
		// return if permission level is not sufficient
		if(qa_user_permit_error('q2apro_quickedit_permission')) {
			$qa_content=qa_content_prepare();
			$qa_content['error'] = qa_lang_html('q2apro_quickedit_lang/access_forbidden');
			return $qa_content;
		}

		// Block known script/bot user agents
		$user_agent = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
		if (
			strpos($user_agent, 'curl') !== false ||
			strpos($user_agent, 'wget') !== false ||
			strpos($user_agent, 'python') !== false ||
			strpos($user_agent, 'bot') !== false ||
			strpos($user_agent, 'scrapy') !== false ||
			strpos($user_agent, 'postman') !== false ||
			strpos($user_agent, 'httpclient') !== false
		) {
			$qa_content = qa_content_prepare();
			$qa_content['error'] = '<div>Access blocked for automated scripts or bots.</div>';
			return $qa_content;
		}

		$userid = qa_get_logged_in_userid();
		$userlevel = qa_get_logged_in_level();
		$c = 2;
		$ocr=(bool)qa_post_text('ocr') ;
		$openai_tagging=(bool)qa_post_text('openai_tagging') ;
		$force=(bool)qa_post_text('force') && $userlevel >= QA_USER_LEVEL_EDITOR ;
		$qa_content=qa_content_prepare();
		if (qa_clicked('changesubmit'))
		{
			$categoryIndexes = $this->build_category_tag_indexes();
			$tags = qa_post_array('tagstring');
			$openai_addnewtags=(bool)qa_post_text('openai_addnewtags') ;
			$min_tags = qa_post_text('min_tags');
			$num_commas = $min_tags - 1;
			if($openai_tagging) {
				$filter0 = " LENGTH(b.tags) - LENGTH(REPLACE(b.tags, ',', '')) < $num_commas  ";
			}
			else{
				$filter0 = '  true ';
			}
			foreach($tags as $tag) {
				//			echo "tag = ".$tag;
				if(!$force)
				{
					$filter=" a.postid in (select postid from ^posts where categoryid is null or categoryid in(select categoryid from ^categories where title like 'Others' or title like 'Unknown Category' or title like 'new' or title like 'Yet to be categorized'))";// and categoryid =6";
				}
				else{
					$filter = true;
				}
				$query = "select a.postid,b.content,b.title,b.tags from ^posttags a, ^posts b where a.postid=b.postid and a.wordid = (select wordid from ^words WHERE word = '".qa_strtolower($tag)."') and $filter and $filter0";
				//echo $query;
				$result = qa_db_query_sub($query);
				$posts = qa_db_read_all_assoc($result);
				$count = 0;
				foreach ($posts as $post)
				{

					$updated = false;
					$tags = $post['tags'];
					$postid = $post['postid'];
					if($openai_tagging) {
						$content = $post['content'];
						$title = $post['title'];
						$count += $this-> openai_process_post($postid, $content, $title, $tags, $openai_addnewtags);
						sleep(1);
					}
					else{

						$fulltagsarray = qa_tagstring_to_tags($tags);
						$userid = qa_get_logged_in_userid();
						foreach ($fulltagsarray as $tagvalue)
						{
							if($tagvalue === $tag) continue;//skip the selection one.
							$category = $this->find_category_for_tag($tagvalue, $categoryIndexes);
							if(!$category) continue;
							$updated = true;
							//echo "($postid, $category, $tagvalue, $userid)";
							//qa_post_set_category($postid, $category);
							qa_post_set_category($postid, $category, $userid);
							break;
						}
						if($updated) $count++;
						//	break;
					}
				}
				if($ocr) {
					$this -> process_submit_ocr($tag);
				}
				/*
				if($openai_tagging) {
					//$tag = qa_post_text('tagstring');
					$min_tags = qa_post_text('min_tags');
					if($tag)
						$count += $this -> openai_process_tags($tag, $min_tags);
				}*/
				$qa_content['custom'.++$c] = "<p>$count posts have been categorized successfully</p>";
			}
		}
		/* start */
		qa_set_template('qp-quickeditcat-page');
		$qa_content['title'] = qa_lang_html('q2apro_quickedit_lang/page_title'); // page title

		// counter for custom html output

		$qa_content['custom'.++$c] = '<script type="text/javascript">
			$(function()
			{
				if (localStorage.getItem("tag_selector")) {
					$("#tag_selector option").eq(localStorage.getItem("tag_selector")).prop("selected", true);
	}
				$("#force, #ocr, #openai_tagging, #openai_addnewtags, #min_tags").on("change", function() {
					if (window.quickEditRefreshResults) window.quickEditRefreshResults();
				});
				if ($("#tag_selector option:selected").length && window.quickEditRefreshResults) {
					window.quickEditRefreshResults();
				}
	});

	function dosubmit(e){ 
		localStorage.setItem("tag_selector", $("option:selected", e).index());
		if (window.quickEditRefreshResults) window.quickEditRefreshResults();}</script>';


		// do pagination
		$start = (int)qa_get('start'); // gets start value from URL
		$pagesize = 500; // items per page
		$tagstring='';

		$tagfilters = qa_post_array('tagstring'); // Multiselect input

		$tagstring = ''; // Default

		if (!empty($tagfilters)) {
			$tagconditions = array();

			foreach ($tagfilters as $tagfilter) {
				$tag = qa_strtolower(trim($tagfilter));
				$tag = qa_db_escape_string($tag); // Sanitize to prevent SQL injection

				$tagconditions[] = "a.postid IN (
					SELECT postid FROM ^posttags 
					WHERE wordid = (
						SELECT wordid FROM ^words 
						WHERE word = '$tag'
	    )
	)";
			}

			// Join with OR to match any of the selected tags
			$tagstring = ' AND (' . implode(' OR ', $tagconditions) . ')';
		}



		$qa_content['form'] =  $this -> tagform();

		// query to get all posts according to pagination, ignore closed questions
		$queryAllPosts = qa_db_query_sub('SELECT a.postid,a.tags,a.title,a.content,format,b.title as category,c.answer_str as answer FROM `^posts` a 
			left join ^ec_answers c on a.postid = c.postid 
			left join ^categories b on a.categoryid = b.categoryid
			WHERE `type` = "Q" 
			AND `closedbyid` IS NULL'. $tagstring.' 
			ORDER BY title 
			LIMIT #,#
', $start, $pagesize);

// initiate output string
$tagtable = '<table class="tagtable" id="quickedittable"> <thead> <tr> <th>No.</th><th>'.qa_lang_html('q2apro_quickedit_lang/th_postid').'</th> <th>Answer</th><th>'.qa_lang_html('q2apro_quickedit_lang/th_questiontitle').'</th><th>'.qa_lang_html('q2apro_quickedit_lang/th_postcategory').'</th> <th>'.qa_lang_html('q2apro_quickedit_lang/th_posttags').'</th> </tr></thead>';
$maxlength = qa_opt('mouseover_content_max_len'); // 480

require_once QA_INCLUDE_DIR.'qa-util-string.php'; // for qa_shorten_string_line()
$blockwordspreg=qa_get_block_words_preg();
$results = qa_db_read_all_assoc($queryAllPosts);
//usort($results, array("q2apro_quickeditcat", "mysorttitle"));
usort($results, array("q2apro_quickedit", "mysorttitle"));
//usort($results, "mysorttitle");
//	print_r($results);
//	exit;
{


}
$count = count($results); // items total
$qa_content['page_links'] = qa_html_page_links(qa_request(), $start, $pagesize, $count, true); // last parameter is prevnext
$rowcnt = 0;
foreach($results as $row) {
	//while ( ($row = qa_db_read_one_assoc($queryAllPosts,true)) !== null ) {
	$text=qa_viewer_text($row['content'], $row['format'], array('blockwordspreg' => $blockwordspreg));
	$contentPreview = $row['title'].". ".qa_html(qa_shorten_string_line($text, $maxlength));
	$tagtable .= '

				<tr data-original="'.$row['postid'].'">
				<td>'.++$rowcnt.'</td>
				<td>
<div style="display:none" id="h-'.$row['postid'].'">'.$contentPreview.'</div>
<a class="tooltips" data-toggle="tooltip" id="'.$row['postid'].'" title="'.$contentPreview.'" target="_blank" href="./'.$row['postid'].'?state=edit-'.$row['postid'].'">'.$row['postid'].'</a></td>
				<td><div class="post_answer_td" data-postid="'.$row['postid'].'"><input class="post_answer" value ="'.$row['answer'].'" /></div></td>

				<td><div class="post_title_td" data-postid="'.$row['postid'].'"><input class="post_title" value="'.htmlspecialchars($row['title'], ENT_QUOTES, "UTF-8").'" /></div></td> 
				<td>'.$row['category'].'
				</td>
				<td style="width:60%"><div class="post_tags_td" data-postid="'.$row['postid'].'"><input class="post_tags" value="'.$row['tags'].'"   name="q" id="tag_edit_'.$row['postid'].'" autocomplete="off" placeholder="Tags" onkeyup="qa_tag_edit_hints('.$row['postid'].')" onmouseup="qa_tag_edit_hints('.$row['postid'].')" /></div>

				<div class="qa-form-tall-note2">
				<span id="tag_edit_examples_title_'.$row['postid'].'" style="display:none;"> </span>
				<span id="tag_edit_complete_title_'.$row['postid'].'" style="display:none;"></span>
				<span id="tag_edit_hints_'.$row['postid'].'"></span></div>
				</td>
				</tr>';
}
$tagtable .= "</table>";

// output into theme
//$qa_content['custom'.++$c]='<p style="font-size:14px;">Click on the post tags to edit them!</p>';
$qa_content['custom'.++$c]='<p>'.qa_lang_html('q2apro_quickedit_lang/edit_hint').'</p>';
$qa_content['custom'.++$c]='<p>'.qa_lang_html('q2apro_quickedit_lang/edit_hint_q').'</p>';
$qa_content['custom'.++$c]= '<div id="quickedit-results-status" role="status" aria-live="polite">' . (int)$count . ' questions</div>'
	. '<div id="quickedit-results">' . $tagtable . '</div>';


return $qa_content;
	}

};


/*
   Omit PHP closing tag to help avoid accidental output
 */
