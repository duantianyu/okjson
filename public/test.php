<?php

/**
 * Definition for a binary tree node.
 * class TreeNode {
 *     public $val = null;
 *     public $left = null;
 *     public $right = null;
 *     function __construct($val = 0, $left = null, $right = null) {
 *         $this->val = $val;
 *         $this->left = $left;
 *         $this->right = $right;
 *     }
 * }
 */


echo array_sum([0.57, 0.01])*100;
exit();

class TreeNode
{
    public $val = null;
    public $left = null;
    public $right = null;

    function __construct($val = 0, $left = null, $right = null)
    {
        $this->val = $val;
        $this->left = $left;
        $this->right = $right;
    }
}

// = [1,0,48,null,null,12,49]

//$node = new TreeNode(1, 0, new TreeNode(3, 8, 10));
$node = new TreeNode(6, 2, 1);
$solution = new Solution();
echo $solution->minDiffInBST($node);


class Solution
{
    public $pre;

    /**
     * @param TreeNode $node
     * @return Integer
     */
    function minDiffInBST($node)
    {
        return $this->getDiff($node, PHP_INT_MAX);
    }

    function getDiff($node, $min)
    {
        if ($node->val === null) {
            $node->val = $this->pre;
        } else {
            $this->pre = $node->val;

            if (isset($node->left) && $node->left !== null) {
                $minLeft = abs($node->val - $node->left);
                $min = min($min, $minLeft);

                if ((isset($node->left->left) && $node->left->left !== null) ||
                    (isset($node->left->right) && $node->left->right !== null)) {
                    $min = $this->getDiff($node->left, $min);
                }
            }

            if (isset($node->right) && $node->right !== null) {
                $minRight = abs($node->val - $node->right);
                $min = min($min, $minRight);

                if ((isset($node->right->left) && $node->right->left !== null) ||
                    (isset($node->right->right) && $node->right->right !== null)) {
                    $min = $this->getDiff($node->right, $min);
                }

            }

            if (isset($node->left) && $node->left !== null && isset($node->right) && $node->right !== null) {
                $minRight = abs($node->left - $node->right);
                $min = min($min, $minRight);
            }


        }

        return $min;
    }

}
