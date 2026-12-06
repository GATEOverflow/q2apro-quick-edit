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

class q2apro_quickedit_main_ajax {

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
		);
	}

	// for url query
	function match_request($request)
	{
		if ($request=='quickeditajax') {
			return true;
		}

		return false;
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

		$filterData = qa_post_text('filterdata');
		if ($filterData !== null) {
			$this->output_filtered_questions($filterData);
			return;
		}

		// AJAX post: we received post data, so it should be the ajax call to update the tags of the post
		$transferString = qa_post_text('ajaxdata'); // holds postid, question title, tags
		if(isset($transferString)) {
			//		header('Access-Control-Allow-Origin: '.qa_path(null));
			$newdata = json_decode($transferString,true);
			$newdata = str_replace('&quot;', '"', $newdata); // see stackoverflow.com/questions/3110487/
			// echo '# '.$newdata['postid'].' ||| '.$newdata['title'].' ||| '.$newdata['tags']; 	return;
			$posttitle = $posttags = $postanswer = null;
			$id = $newdata['id'];
			$postid = $newdata['postid'];
			if($id == 1)
				$posttitle = $newdata['data'];
			else if($id == 2)
				$posttags = $newdata['data'];
			else if($id == 3)
				$postanswer = $newdata['data'];
			else
			{
				header('HTTP/1.1 500 Internal Server Booboo');
				header('Content-Type: application/json; charset=UTF-8');
				echo json_encode('tags=Invalid Update');
				return;
			}
			if(!$postid){// || (!$posttitle && !$posttags && !$postanswer )  ) {
				header('HTTP/1.1 500 Internal Server Booboo');
				header('Content-Type: application/json; charset=UTF-8');
				die(json_encode(array('message' => 'ERROR', 'detail' => 'No postid')));
			}
			else {
				require_once QA_INCLUDE_DIR.'app/users.php';
				$userid = qa_get_logged_in_userid();
				// process new tags
				require_once QA_INCLUDE_DIR.'qa-app-posts.php';
				if($id == 1)
				{
					qa_post_set_content($postid, $posttitle, null, null, null, null,null, $userid, null, null); 
					$tags = "newtitle=$posttitle"; // correctly parse tags string
				}
				else if($id == 2)
				{
					$tags="";
					$tagsIn = str_replace(' ', ',', $posttags); // convert spaces to comma
					qa_post_set_content($postid, null, null, null, $tagsIn, null,null, $userid, null, null); 
					$tags = qa_post_tags_to_tagstring($tagsIn); // correctly parse tags string

				}
				else if ($id == 3)
				{
					$query = "insert into ^ec_answers(postid, answer_str) values(#, $) on duplicate key update answer_str = $";
					qa_db_query_sub($query,$postid, $postanswer, $postanswer);
					$tags = "tags=answer_updated"; // correctly parse tags string
				}
			} // end db update

			// header('Content-Type: text/plain; charset=utf-8');
			// echo 'updated postid: '.$postid.' with tags: '.$tags;

			// ajax return array data to write back into table
			$arrayBack = array(
				'postid' => $postid,
				'title' => $posttitle,
				'tags' => $tags,
				'answer' => $postanswer
			);
			echo json_encode($arrayBack);
			return;
		} // end POST data
	}

	private function output_filtered_questions($filterData)
	{
		header('Content-Type: application/json; charset=utf-8');
		$filters = json_decode($filterData, true);
		if (!is_array($filters)) {
			header('HTTP/1.1 400 Bad Request');
			echo json_encode(['error' => 'Invalid filter data.']);
			return;
		}

		$tags = array_values(array_unique(array_filter(array_map(function ($tag) {
			return is_scalar($tag) ? strtolower(trim((string)$tag)) : '';
		}, $filters['tags'] ?? []))));
		if (!$tags) {
			echo json_encode(['count' => 0, 'html' => '<p>Select one or more tags to load matching questions.</p>']);
			return;
		}

		$force = !empty($filters['force']) && qa_get_logged_in_level() >= QA_USER_LEVEL_EDITOR;
		$useOpenAiFilter = !empty($filters['openai_tagging']);
		$minimumTags = max(1, min(20, (int)($filters['min_tags'] ?? 3)));
		$sql = 'SELECT DISTINCT p.postid,p.tags,p.title,p.content,p.format,c.title AS category,a.answer_str AS answer '
			. 'FROM ^posts p LEFT JOIN ^categories c ON c.categoryid = p.categoryid '
			. 'LEFT JOIN ^ec_answers a ON a.postid = p.postid '
			. 'WHERE p.type = "Q" AND p.closedbyid IS NULL '
			. 'AND p.postid IN (SELECT pt.postid FROM ^posttags pt JOIN ^words w ON w.wordid = pt.wordid '
			. 'WHERE w.word IN ($) AND FIND_IN_SET(w.word, p.tags) > 0)';
		$args = [$tags];
		if (!$force) {
			$sql .= ' AND (p.categoryid IS NULL OR p.categoryid IN '
				. '(SELECT categoryid FROM ^categories WHERE title IN ("Others", "Unknown Category", "new", "Yet to be categorized")))';
		}
		if ($useOpenAiFilter) {
			$sql .= ' AND LENGTH(p.tags) - LENGTH(REPLACE(p.tags, ",", "")) < #';
			$args[] = $minimumTags - 1;
		}
		$sql .= ' ORDER BY p.title LIMIT #';
		$args[] = 500;
		$rows = qa_db_read_all_assoc(qa_db_query_sub($sql, ...$args));

		require_once QA_INCLUDE_DIR . 'qa-util-string.php';
		$maxLength = (int)qa_opt('mouseover_content_max_len');
		$blockWords = qa_get_block_words_preg();
		$html = '<table class="tagtable" id="quickedittable"><thead><tr>'
			. '<th>No.</th><th>Post ID</th><th>Answer</th><th>Question title</th><th>Category</th><th>Tags</th>'
			. '</tr></thead><tbody>';
		foreach ($rows as $index => $row) {
			$postId = (int)$row['postid'];
			$text = qa_viewer_text($row['content'], $row['format'], ['blockwordspreg' => $blockWords]);
			$preview = qa_html(qa_shorten_string_line($row['title'] . '. ' . $text, $maxLength));
			$html .= '<tr data-original="' . $postId . '"><td>' . ($index + 1) . '</td>'
				. '<td><div style="display:none" id="h-' . $postId . '">' . $preview . '</div>'
				. '<a class="tooltips" data-toggle="tooltip" id="' . $postId . '" title="' . $preview . '" target="_blank" href="./' . $postId . '?state=edit-' . $postId . '">' . $postId . '</a></td>'
				. '<td><div class="post_answer_td" data-postid="' . $postId . '"><input class="post_answer" value="' . qa_html($row['answer'] ?? '') . '"></div></td>'
				. '<td><div class="post_title_td" data-postid="' . $postId . '"><input class="post_title" value="' . qa_html($row['title']) . '"></div></td>'
				. '<td>' . qa_html($row['category'] ?? '') . '</td>'
				. '<td><div class="post_tags_td" data-postid="' . $postId . '"><input class="post_tags" value="' . qa_html($row['tags']) . '" name="q" id="tag_edit_' . $postId . '" autocomplete="off" placeholder="Tags" onkeyup="qa_tag_edit_hints(' . $postId . ')" onmouseup="qa_tag_edit_hints(' . $postId . ')"></div>'
				. '<div class="qa-form-tall-note2"><span id="tag_edit_examples_title_' . $postId . '" style="display:none"></span>'
				. '<span id="tag_edit_complete_title_' . $postId . '" style="display:none"></span>'
				. '<span id="tag_edit_hints_' . $postId . '"></span></div></td></tr>';
		}
		$html .= '</tbody></table>';
		echo json_encode(['count' => count($rows), 'html' => $html], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	}

};


/*
   Omit PHP closing tag to help avoid accidental output
 */
